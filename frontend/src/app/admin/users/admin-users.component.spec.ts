import { TestBed } from '@angular/core/testing';
import { Dialog } from '@angular/cdk/dialog';
import { Subject } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Router, provideRouter } from '@angular/router';
import { API_BASE_URL } from '../../core/api';
import { AuthService } from '../../core/auth/auth.service';
import { Lang } from '../../core/i18n/language';
import { LanguageService } from '../../core/i18n/language.service';
import { normalizeEmail, sha256Hex } from '../../shared/user-avatar/gravatar';
import { AdminUsersComponent } from './admin-users.component';
import { AdminUserDto } from '../admin.models';

const user = (id: number, over: Partial<AdminUserDto> = {}): AdminUserDto => ({
  id,
  email: `u${id}@x`,
  status: 'pending_approval',
  roles: ['ROLE_USER'],
  createdAt: 'x',
  approvedAt: null,
  identities: [],
  feedsCount: 0,
  tagsCount: 0,
  lastLoginAt: null,
  trialEndsAt: null,
  maxSubscriptions: null,
  ...over,
});

describe('AdminUsersComponent', () => {
  let ctrl: HttpTestingController;
  let dialogClosed: Subject<boolean | undefined>;
  const dialogOpen = jest.fn(() => ({ closed: dialogClosed }));

  function mount(currentId = 99, lang: Lang = 'en') {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: { user: () => ({ id: currentId }) } },
        { provide: LanguageService, useValue: { lang: () => lang } },
        { provide: Dialog, useValue: { open: dialogOpen } },
      ],
    });
    const fixture = TestBed.createComponent(AdminUsersComponent);
    fixture.detectChanges(); // ngOnInit → initial list
    ctrl = TestBed.inject(HttpTestingController);
    return fixture;
  }

  beforeEach(() => {
    dialogClosed = new Subject<boolean | undefined>();
    dialogOpen.mockClear();
  });

  afterEach(() => {
    ctrl.verify();
    jest.restoreAllMocks();
  });

  it('loads all users on init and renders rows', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1), user(2)] });
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).textContent).toContain('u1@x');
    expect((fixture.nativeElement as HTMLElement).textContent).toContain('u2@x');
  });

  it('loads once without a status param and filters in the browser', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active' }), user(2, { status: 'suspended' })],
    });
    fixture.componentInstance.setFilter('suspended');
    ctrl.expectNone(() => true);
    expect(fixture.componentInstance.visibleUsers().map((listed) => listed.id)).toEqual([2]);
  });

  it('counts every status and the total', () => {
    const component = mount().componentInstance;
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [
        user(1, { status: 'active' }),
        user(2, { status: 'active' }),
        user(3, { status: 'pending_approval' }),
        user(4, { status: 'suspended' }),
      ],
    });
    expect(component.counts()).toEqual({
      all: 4,
      active: 2,
      pending_approval: 1,
      pending_verification: 0,
      rejected: 0,
      suspended: 1,
    });
  });

  it('lists pending accounts first under All, in server order otherwise', () => {
    const component = mount().componentInstance;
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [
        user(1, { status: 'active' }),
        user(2, { status: 'pending_verification' }),
        user(3, { status: 'active' }),
        user(4, { status: 'pending_approval' }),
      ],
    });
    expect(component.visibleUsers().map((listed) => listed.id)).toEqual([2, 4, 1, 3]);
    component.setFilter('active');
    expect(component.visibleUsers().map((listed) => listed.id)).toEqual([1, 3]);
  });

  it('keeps the selected filter across the reload an action triggers', () => {
    const component = mount().componentInstance;
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1), user(2, { status: 'active' })],
    });
    component.setFilter('pending_approval');
    component.act(user(1), 'approve');
    ctrl.expectOne('https://api.test/api/admin/users/1/approve').flush({ status: 'active' });
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active' }), user(2, { status: 'active' }), user(3)],
    });
    expect(component.filter()).toBe('pending_approval');
    expect(component.visibleUsers().map((listed) => listed.id)).toEqual([3]);
  });

  it('offers Reject only on a pending account that is not the admin', () => {
    const component = mount(1).componentInstance;
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
    expect(component.canReject(user(1))).toBe(false);
    expect(component.canReject(user(2))).toBe(true);
    expect(component.canReject(user(2, { status: 'active' }))).toBe(false);
    expect(component.isPending(user(2, { status: 'pending_verification' }))).toBe(true);
    expect(component.isPending(user(2, { status: 'rejected' }))).toBe(false);
    expect(component.isSelf(user(1))).toBe(true);
  });

  it('re-fetches after an action', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.componentInstance.act(user(1), 'approve');
    ctrl.expectOne('https://api.test/api/admin/users/1/approve').flush({ status: 'active' });
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
  });

  it('keeps the loaded list and shows an inline error when an action fails', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();
    const component = fixture.componentInstance;

    component.act(user(1), 'approve');
    ctrl
      .expectOne('https://api.test/api/admin/users/1/approve')
      .flush(
        { type: 'about:blank', title: 'Gone', status: 422 },
        { status: 422, statusText: 'Unprocessable' },
      );

    // The failure surfaces on actionError (inline), NOT on error (which would
    // replace the whole list), and the rows survive.
    expect(component.actionError()?.title).toBe('Gone');
    expect(component.error()).toBeNull();
    expect(component.users().length).toBe(1);

    fixture.detectChanges();
    const dismiss = fixture.nativeElement.querySelector(
      '[role="alert"] button',
    ) as HTMLButtonElement;
    expect(dismiss.textContent?.trim()).toBe('Dismiss');
    dismiss.click();
    expect(component.actionError()).toBeNull();
  });

  it('retries the load when the load-error banner action is clicked', () => {
    const fixture = mount();
    ctrl
      .expectOne('https://api.test/api/admin/users')
      .flush(
        { type: 'about:blank', title: 'Down', status: 500 },
        { status: 500, statusText: 'Server Error' },
      );
    fixture.detectChanges();

    const retry = fixture.nativeElement.querySelector('[role="alert"] button') as HTMLButtonElement;
    expect(retry.textContent?.trim()).toBe('Retry');
    retry.click();

    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
  });

  it('rejects only after the confirm dialog is confirmed', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();

    fixture.componentInstance.confirmThenReject(user(1));
    expect(dialogOpen).toHaveBeenCalled();
    ctrl.expectNone('https://api.test/api/admin/users/1/reject');

    dialogClosed.next(true);
    ctrl.expectOne('https://api.test/api/admin/users/1/reject').flush({});
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
  });

  it('does nothing when the confirm dialog is cancelled', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();

    fixture.componentInstance.confirmThenReject(user(1));
    dialogClosed.next(false);
    ctrl.expectNone('https://api.test/api/admin/users/1/reject');
  });

  it('derives two-word initials from the email local part', () => {
    const component = mount().componentInstance;
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
    expect(component.avatarName(user(1, { email: 'jamie.park@example.com' }))).toBe('jamie park');
    expect(component.avatarName(user(1, { email: 'probe-17@example.com' }))).toBe('probe 17');
    expect(component.avatarName(user(1, { email: '.a__b+-c.@example.com' }))).toBe('a b c');
  });

  it('labels the sign-up date in the active language', () => {
    const component = mount(99, 'de').componentInstance;
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
    expect(component.signedUpLabel(user(1, { createdAt: '2026-07-29T09:00:00+00:00' }))).toBe(
      '29. Juli 2026',
    );
  });

  it('shows the footprint counts and links each row to the detail page', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [
        user(1, {
          status: 'active',
          feedsCount: 12,
          tagsCount: 3,
          lastLoginAt: '2026-07-29T09:00:00+00:00',
        }),
      ],
    });
    fixture.detectChanges();

    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('12 feeds');
    expect(text).toContain('3 tags');
    expect(text).toContain('Last login July 29, 2026');

    const link = fixture.nativeElement.querySelector('a[href="/settings/admin/users/1"]');
    expect(link).not.toBeNull();
  });

  it('says an account that never signed in never signed in, as a whole phrase', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active', feedsCount: 0, tagsCount: 0, lastLoginAt: null })],
    });
    fixture.detectChanges();

    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('Never signed in');
    expect(text).not.toContain('Last login');
  });

  it('hides the filter counts until the list has loaded', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelectorAll('.filters .count').length).toBe(0);

    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();
    expect(element.querySelectorAll('.filters .count').length).toBe(6);
  });

  it('hides the filter counts while the list failed to load', () => {
    const fixture = mount();
    ctrl
      .expectOne('https://api.test/api/admin/users')
      .flush(
        { type: 'about:blank', title: 'Down', status: 500 },
        { status: 500, statusText: 'Server Error' },
      );
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelectorAll('.filters .count').length).toBe(
      0,
    );
  });

  it('does not run adjacent counts together in the rendered text', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active', feedsCount: 12, tagsCount: 3 })],
    });
    fixture.detectChanges();

    const text = fixture.nativeElement.textContent as string;
    expect(text).not.toContain('feeds3');
  });

  it('formats the last-login date in the active UI language via Intl, not a fixed locale', () => {
    const en = mount(99, 'en');
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active', lastLoginAt: '2026-07-29T09:00:00+00:00' })],
    });
    en.detectChanges();
    const enText = en.nativeElement.textContent as string;
    expect(enText).toContain('July 29, 2026');

    const de = mount(99, 'de');
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active', lastLoginAt: '2026-07-29T09:00:00+00:00' })],
    });
    de.detectChanges();
    const deText = de.nativeElement.textContent as string;
    expect(deText).toContain('29. Juli 2026');

    // The two locales must actually render differently — this is what a static
    // LOCALE_ID (which DatePipe reads, and which this app never sets) cannot do.
    expect(enText).not.toBe(deText);
  });

  it("uses the openDetail translation as the row link's accessible name, alongside the email", () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();

    const link = fixture.nativeElement.querySelector('a[href="/settings/admin/users/1"]');
    const label = link.getAttribute('aria-label') as string;
    expect(label).toContain('u1@x');
    expect(label).toContain('View details');
  });

  it('shows skeleton rows instead of a spinner while the list loads', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('app-skeleton')).not.toBeNull();
    expect(element.querySelector('app-spinner')).toBeNull();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
  });

  it('renders the queue as a settings group with its filters in the header', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('app-settings-group')).not.toBeNull();
    expect(element.querySelector('.g-head .filters')).not.toBeNull();
  });

  it('flags a row whose trial has expired', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [
        user(1, { trialEndsAt: new Date(Date.now() - 86_400_000).toISOString() }),
        user(2, { trialEndsAt: null }),
      ],
    });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelectorAll('.trial-expired').length).toBe(1);
  });

  function rows(fixture: { nativeElement: unknown }): HTMLElement[] {
    return Array.from((fixture.nativeElement as HTMLElement).querySelectorAll('ul.users > li.row'));
  }

  function buttonLabels(row: HTMLElement): string[] {
    return Array.from(row.querySelectorAll('button')).map((button) => button.textContent!.trim());
  }

  it('renders Approve and Reject only on pending rows, and no Suspend anywhere', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1), user(2, { status: 'active' })],
    });
    fixture.detectChanges();

    const [pending, active] = rows(fixture);
    expect(buttonLabels(pending)).toEqual(['Approve', 'Reject']);
    expect(active.querySelectorAll('button').length).toBe(0);
    expect(buttonLabels(fixture.nativeElement)).not.toContain('Suspend');
  });

  it('shows a status badge only for accounts that are not active', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1), user(2, { status: 'active' })],
    });
    fixture.detectChanges();

    const [pending, active] = rows(fixture);
    expect(pending.querySelectorAll('.badge').length).toBe(1);
    expect(active.querySelectorAll('.badge').length).toBe(0);
  });

  it('marks the signed-in admin’s row with You', () => {
    const fixture = mount(1);
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active' }), user(2, { status: 'active' })],
    });
    fixture.detectChanges();

    const [own, other] = rows(fixture);
    expect(own.textContent).toContain('You');
    expect(other.textContent).not.toContain('You');
  });

  it('pluralises feed and tag counts', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { status: 'active', feedsCount: 1, tagsCount: 1 })],
    });
    fixture.detectChanges();

    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('1 feed');
    expect(text).toContain('1 tag');
    expect(text).not.toContain('1 feeds');
    expect(text).not.toContain('1 tags');
  });

  it('shows the sign-up date and providers on a pending row instead of the footprint', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { createdAt: '2026-11-27T10:00:00+00:00', identities: ['google'] })],
    });
    fixture.detectChanges();

    const text = rows(fixture)[0].textContent as string;
    expect(text).toContain('Signed up November 27, 2026');
    expect(text).toContain('google');
    expect(text).not.toContain('feeds');
  });

  it('prints each filter count in its pill', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1), user(2, { status: 'active' })],
    });
    fixture.detectChanges();

    const pills = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll('.filters button'),
    );
    expect(pills.every((pill) => pill.querySelector('span.count') !== null)).toBe(true);
    expect(pills[0].textContent).toContain('2');
    expect(pills[0].textContent).toContain('All');
    expect(pills[0].getAttribute('aria-pressed')).toBe('true');
    expect(pills[0].classList).toContain('on');
  });

  it('approving from a row calls the API and does not navigate', () => {
    const fixture = mount();
    const navigate = jest.spyOn(TestBed.inject(Router), 'navigateByUrl');
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();

    const approve = rows(fixture)[0].querySelector('.acts button') as HTMLButtonElement;
    approve.click();

    ctrl.expectOne('https://api.test/api/admin/users/1/approve').flush({ status: 'active' });
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [] });
    expect(navigate).not.toHaveBeenCalled();
  });

  it('keeps the actions outside the row link so the stretched link never contains them', () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.detectChanges();

    const row = rows(fixture)[0];
    expect(row.querySelector('a.email button')).toBeNull();
    expect(row.querySelector('.acts')!.closest('a')).toBeNull();
    expect(row.lastElementChild!.matches('app-icon.chev')).toBe(true);
  });

  async function untilAvatarImage(
    fixture: ReturnType<typeof mount>,
    row: number,
  ): Promise<HTMLImageElement | null> {
    for (let attempt = 0; attempt < 20; attempt++) {
      fixture.detectChanges();
      const image = rows(fixture)[row].querySelector('app-avatar img');
      if (image) return image as HTMLImageElement;
      await new Promise((resolve) => setTimeout(resolve));
    }
    return null;
  }

  async function sha256OfEmail(email: string): Promise<string> {
    return sha256Hex(normalizeEmail(email));
  }

  it('shows initials until the gravatar hash resolves, then the gravatar image', async () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({
      users: [user(1, { email: ' Jamie.Park@Example.com ' })],
    });
    fixture.detectChanges();
    expect(rows(fixture)[0].querySelector('app-avatar img')).toBeNull();
    expect(rows(fixture)[0].querySelector('app-avatar .initials')!.textContent).toContain('JP');

    const image = await untilAvatarImage(fixture, 0);
    const hash = await sha256OfEmail('jamie.park@example.com');
    expect(image!.src.startsWith('https://www.gravatar.com/avatar/')).toBe(true);
    expect(image!.src).toContain(hash);
    expect(image!.src).toContain('s=64');
  });

  it('falls back to initials when the gravatar image fails, without asking the proxy', async () => {
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    const image = await untilAvatarImage(fixture, 0);
    image!.dispatchEvent(new Event('error'));
    for (let attempt = 0; attempt < 20; attempt++) {
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    }
    expect(rows(fixture)[0].querySelector('app-avatar img')).toBeNull();
    expect(rows(fixture)[0].querySelector('app-avatar .initials')).not.toBeNull();
  });

  it('ignores hashes that resolve after a newer load replaced the list', async () => {
    const digest = crypto.subtle.digest.bind(crypto.subtle);
    let releaseFirstLoad!: () => void;
    const firstLoadHeld = new Promise<void>((resolve) => (releaseFirstLoad = resolve));
    jest.spyOn(crypto.subtle, 'digest').mockImplementationOnce(async (algorithm, bytes) => {
      await firstLoadHeld;
      return digest(algorithm, bytes);
    });
    const settle = async () => {
      for (let attempt = 0; attempt < 10; attempt++) {
        await new Promise((resolve) => setTimeout(resolve));
      }
    };
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    fixture.componentInstance.load();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(2)] });
    await settle();
    expect(fixture.componentInstance.gravatarUrl(user(2))).not.toBeNull();

    releaseFirstLoad();
    await settle();
    expect(fixture.componentInstance.gravatarUrl(user(1))).toBeNull();
    expect(fixture.componentInstance.gravatarUrl(user(2))).not.toBeNull();
  });

  it('keeps initials when the email cannot be hashed', async () => {
    jest.spyOn(crypto.subtle, 'digest').mockRejectedValue(new Error('no crypto'));
    const fixture = mount();
    ctrl.expectOne('https://api.test/api/admin/users').flush({ users: [user(1)] });
    for (let attempt = 0; attempt < 10; attempt++) {
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    }
    expect(fixture.componentInstance.gravatarUrl(user(1))).toBeNull();
    expect(rows(fixture)[0].querySelector('app-avatar img')).toBeNull();
    expect(rows(fixture)[0].querySelector('app-avatar .initials')).not.toBeNull();
  });
});
