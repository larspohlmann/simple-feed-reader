import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Dialog } from '@angular/cdk/dialog';
import { By } from '@angular/platform-browser';
import { ActivatedRoute, provideRouter, Router } from '@angular/router';
import { Subject, of } from 'rxjs';
import { ConfirmOutcome } from '../../shared/confirm-dialog/confirm-dialog.component';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { AuthService } from '../../core/auth/auth.service';
import { Lang } from '../../core/i18n/language';
import { LanguageService } from '../../core/i18n/language.service';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { AdminUserDetailComponent } from './admin-user-detail.component';
import { AdminUserLimitsComponent } from './admin-user-limits.component';

const detail = {
  user: {
    id: 7,
    email: 'detailed@example.com',
    status: 'active',
    roles: ['ROLE_USER'],
    locale: 'en',
    createdAt: '2026-01-01T09:00:00+00:00',
    approvedAt: '2026-01-02T09:00:00+00:00',
    lastLoginAt: '2026-07-29T09:00:00+00:00',
    identities: ['password', 'google'],
  },
  footprint: {
    feedsCount: 2,
    tagsCount: 1,
    feedsLimit: 500,
    staleFeedsCount: 1,
    // null on purpose: a present login next to an absent refresh proves the two
    // date rows, and their "never" fallbacks, are not interchangeable.
    lastRefreshAt: null,
    dormant: false,
  },
  limits: {
    trialEndsAt: null,
    maxSubscriptions: null,
  },
};

function groupTitles(root: HTMLElement): string[] {
  return Array.from(root.querySelectorAll('app-settings-group .g-title'), (title) =>
    (title.textContent ?? '').trim(),
  );
}

function group(root: HTMLElement, title: string): HTMLElement {
  const groups = Array.from(root.querySelectorAll<HTMLElement>('app-settings-group'));
  const found = groups.find(
    (candidate) => candidate.querySelector('.g-title')?.textContent?.trim() === title,
  );
  if (!found) throw new Error(`No "${title}" group`);
  return found;
}

function rowValues(root: HTMLElement, title: string): Record<string, string> {
  const rows = Array.from(group(root, title).querySelectorAll('app-settings-row'));
  return Object.fromEntries(
    rows.map((row) => [
      (row.querySelector('.row-title')?.textContent ?? '').trim(),
      (row.querySelector('.row-control')?.textContent ?? '').trim(),
    ]),
  );
}

function buttonLabels(root: Element | null | undefined): string[] {
  return Array.from(root?.querySelectorAll('button') ?? [], (button) =>
    (button.textContent ?? '').trim(),
  );
}

describe('AdminUserDetailComponent', () => {
  let ctrl: HttpTestingController;
  let dialogClosed: Subject<ConfirmOutcome | undefined>;
  const dialogOpen = jest.fn(() => ({ closed: dialogClosed }));

  function mount(currentId = 99, id = '7', lang: Lang = 'en') {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [
        // The active Transloco language must move together with the
        // LanguageService stub below: "never"/"nie" comes from Transloco while
        // the dates come from LanguageService feeding Intl directly.
        provideTranslocoTesting({
          translocoConfig: {
            availableLangs: ['en', 'de'],
            defaultLang: lang,
            reRenderOnLangChange: true,
          },
        }),
      ],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: { user: () => ({ id: currentId }) } },
        { provide: LanguageService, useValue: { lang: () => lang } },
        { provide: Dialog, useValue: { open: dialogOpen } },
        { provide: ActivatedRoute, useValue: { paramMap: of({ get: () => id }) } },
      ],
    });
    const fixture = TestBed.createComponent(AdminUserDetailComponent);
    ctrl = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    return fixture;
  }

  function mountLoaded(overrides: object = {}, currentId = 99) {
    const fixture = mount(currentId);
    ctrl.expectOne('https://api.test/api/admin/users/7').flush({ ...detail, ...overrides });
    fixture.detectChanges();
    return { fixture, root: fixture.nativeElement as HTMLElement };
  }

  function limitsRows(fixture: ReturnType<typeof mount>): AdminUserLimitsComponent {
    return fixture.debugElement.query(By.directive(AdminUserLimitsComponent))
      .componentInstance as AdminUserLimitsComponent;
  }

  beforeEach(() => {
    dialogClosed = new Subject<ConfirmOutcome | undefined>();
    dialogOpen.mockClear();
  });

  afterEach(() => ctrl.verify());

  it('renders the header, Limits, Account and Danger zone groups and no tag or feed list', () => {
    const { root } = mountLoaded();

    expect(root.querySelector('app-admin-user-header h2')?.textContent).toContain(
      'detailed@example.com',
    );
    expect(groupTitles(root)).toEqual(['Limits', 'Account', 'Danger zone']);
    expect(group(root, 'Limits').querySelector('app-admin-user-limits')).not.toBeNull();
    const headings = Array.from(root.querySelectorAll('h2, h3'), (heading) =>
      (heading.textContent ?? '').trim(),
    );
    expect(headings).not.toContain('Tags');
    expect(headings).not.toContain('Feeds');
  });

  it('shows the account dates in full, each in its own row', () => {
    const { root } = mountLoaded();

    expect(rowValues(root, 'Account')).toEqual({
      Registered: 'January 1, 2026',
      Approved: 'January 2, 2026',
      'Last login': 'July 29, 2026',
      'Last refresh': 'never',
      'Sign-in method': 'password · google',
    });
  });

  it('renders "never" instead of a dash when the account has not yet been approved', () => {
    const { root } = mountLoaded({ user: { ...detail.user, approvedAt: null } });

    expect(rowValues(root, 'Account')['Approved']).toBe('never');
  });

  it('lists sign-in methods only when the account has some', () => {
    const { root } = mountLoaded({ user: { ...detail.user, identities: [] } });

    expect(Object.keys(rowValues(root, 'Account'))).toEqual([
      'Registered',
      'Approved',
      'Last login',
      'Last refresh',
    ]);
  });

  it('formats every date in the active UI language via Intl, not a fixed locale', () => {
    const fixture = mount(99, '7', 'de');
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;

    const values = Object.values(rowValues(root, 'Konto'));
    expect(values.slice(0, 4)).toEqual([
      '1. Januar 2026',
      '2. Januar 2026',
      '29. Juli 2026',
      'nie',
    ]);
  });

  it('shows an error banner instead of a blank screen when the account does not exist', () => {
    const fixture = mount(99, '404404');
    ctrl
      .expectOne('https://api.test/api/admin/users/404404')
      .flush(
        { type: 'about:blank', title: 'Not found', status: 404 },
        { status: 404, statusText: 'Not Found' },
      );
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;

    expect(groupTitles(root)).toEqual(['Account details']);
    expect(group(root, 'Account details').querySelector('[role="alert"]')?.textContent).toContain(
      'Not found',
    );
  });

  it('retries the load when the load-error banner action is clicked', () => {
    const fixture = mount(99, '404404');
    ctrl
      .expectOne('https://api.test/api/admin/users/404404')
      .flush(
        { type: 'about:blank', title: 'Not found', status: 404 },
        { status: 404, statusText: 'Not Found' },
      );
    fixture.detectChanges();

    const retry = fixture.nativeElement.querySelector('[role="alert"] button') as HTMLButtonElement;
    expect(retry.textContent?.trim()).toBe('Retry');
    retry.click();

    ctrl.expectOne('https://api.test/api/admin/users/404404').flush(detail);
  });

  it('shows a failed action above the header and dismisses it when its action is clicked', () => {
    const { fixture, root } = mountLoaded({ user: { ...detail.user, status: 'pending_approval' } });

    fixture.componentInstance.act('approve');
    ctrl
      .expectOne('https://api.test/api/admin/users/7/approve')
      .flush(
        { type: 'about:blank', title: 'Gone', status: 422 },
        { status: 422, statusText: 'Unprocessable' },
      );
    fixture.detectChanges();

    const banner = root.querySelector('[role="alert"]') as HTMLElement;
    expect(banner.textContent).toContain('Gone');
    const header = root.querySelector('app-admin-user-header') as HTMLElement;
    expect(banner.compareDocumentPosition(header) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

    const dismiss = banner.querySelector('button') as HTMLButtonElement;
    expect(dismiss.textContent?.trim()).toBe('Dismiss');
    dismiss.click();
    fixture.detectChanges();

    expect(root.querySelector('[role="alert"]')).toBeNull();
  });

  it('offers Approve and Reject in the header for a pending account, and reloads after approving', () => {
    const { root } = mountLoaded({ user: { ...detail.user, status: 'pending_approval' } });

    expect(buttonLabels(root.querySelector('app-admin-user-header .actions'))).toEqual([
      'Approve',
      'Reject',
    ]);

    const approve = root.querySelector('app-admin-user-header .actions button') as HTMLElement;
    approve.click();
    ctrl.expectOne('https://api.test/api/admin/users/7/approve').flush({ status: 'active' });
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
  });

  it('keeps the header and limits mounted while the reload after an action is pending', () => {
    const { fixture, root } = mountLoaded({ user: { ...detail.user, status: 'pending_approval' } });
    const header = root.querySelector('app-admin-user-header');
    const limits = limitsRows(fixture);

    fixture.componentInstance.act('approve');
    ctrl.expectOne('https://api.test/api/admin/users/7/approve').flush({ status: 'active' });
    const reload = ctrl.expectOne('https://api.test/api/admin/users/7');
    fixture.detectChanges();

    expect(root.querySelector('app-admin-user-header')).toBe(header);
    expect(limitsRows(fixture)).toBe(limits);
    expect(root.querySelector('app-skeleton')).toBeNull();
    reload.flush(detail);
  });

  it('offers Suspend in the header for an active account', () => {
    const { root } = mountLoaded();

    expect(buttonLabels(root.querySelector('app-admin-user-header .actions'))).toEqual(['Suspend']);
  });

  it("hides the Danger zone delete row on the admin's own account", () => {
    const { root } = mountLoaded({}, 7);

    expect(groupTitles(root)).toEqual(['Limits', 'Account']);
    expect(buttonLabels(root)).not.toContain('Delete account…');
  });

  it("leaves no account action on the admin's own account but the limits", () => {
    const { root } = mountLoaded({}, 7);

    expect(buttonLabels(root.querySelector('app-admin-user-header'))).toEqual([]);
  });

  it('suspends only after the confirm dialog is confirmed, for an account that is not the admin', () => {
    const { root } = mountLoaded();

    (root.querySelector('app-admin-user-header .actions button') as HTMLElement).click();
    expect(dialogOpen).toHaveBeenCalled();
    ctrl.expectNone('https://api.test/api/admin/users/7/suspend');

    dialogClosed.next('confirmed');
    ctrl.expectOne('https://api.test/api/admin/users/7/suspend').flush({ status: 'suspended' });
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
  });

  it('does nothing when the confirm dialog is cancelled', () => {
    const { fixture } = mountLoaded();

    fixture.componentInstance.confirmThenAct('suspend');
    dialogClosed.next('cancelled');
    ctrl.expectNone('https://api.test/api/admin/users/7/suspend');
  });

  it('offers Delete in the Danger zone for a rejected account', () => {
    const { root } = mountLoaded({ user: { ...detail.user, status: 'rejected' } });

    expect(rowValues(root, 'Danger zone')).toEqual({ 'Delete account': 'Delete account…' });
    expect(group(root, 'Danger zone').textContent).toContain(
      'Removes the account and everything it owns. This cannot be undone.',
    );
  });

  it('deletes the account and returns straight to the settings user list once confirmed', () => {
    const { root } = mountLoaded();
    const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

    (group(root, 'Danger zone').querySelector('button') as HTMLElement).click();
    dialogClosed.next('confirmed');

    const request = ctrl.expectOne('https://api.test/api/admin/users/7');
    expect(request.request.method).toBe('DELETE');
    request.flush(null, { status: 204, statusText: 'No Content' });

    expect(navigate).toHaveBeenCalledWith(['/settings/admin/users']);
  });

  it('passes the account email as the required confirmation text', () => {
    const { fixture } = mountLoaded();

    fixture.componentInstance.confirmThenDelete();

    // dialogOpen's no-argument mock types its calls as the empty tuple.
    const [, config] = dialogOpen.mock.calls.at(-1) as unknown as [unknown, { data: ConfirmData }];
    expect(config.data.requireText).toBe('detailed@example.com');
    expect(config.data.confirmLabel).toBe('Delete account');
  });

  it('does not delete the account when the confirm dialog is cancelled', () => {
    const { fixture } = mountLoaded();

    fixture.componentInstance.confirmThenDelete();
    dialogClosed.next('cancelled');
    ctrl.expectNone('https://api.test/api/admin/users/7');
  });

  it('starts a trial, clears it and saves a limit through the API when the limits rows emit', () => {
    const { fixture } = mountLoaded();

    limitsRows(fixture).trialStarted.emit(30);
    const start = ctrl.expectOne('https://api.test/api/admin/users/7/trial');
    expect(start.request.method).toBe('POST');
    expect(start.request.body).toEqual({ days: 30 });
    start.flush({ status: 'active', trialEndsAt: null });
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
    fixture.detectChanges();

    limitsRows(fixture).trialCleared.emit();
    const clear = ctrl.expectOne('https://api.test/api/admin/users/7/trial');
    expect(clear.request.method).toBe('DELETE');
    clear.flush({ status: 'active', trialEndsAt: null });
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
    fixture.detectChanges();

    limitsRows(fixture).limitSaved.emit(42);
    const save = ctrl.expectOne('https://api.test/api/admin/users/7/subscription-limit');
    expect(save.request.method).toBe('PUT');
    expect(save.request.body).toEqual({ maxSubscriptions: 42 });
    save.flush({ maxSubscriptions: 42 });
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
  });

  it('shows a failed limits action in the action banner', () => {
    const { fixture, root } = mountLoaded();

    limitsRows(fixture).limitSaved.emit(null);
    ctrl
      .expectOne('https://api.test/api/admin/users/7/subscription-limit')
      .flush(
        { type: 'about:blank', title: 'Too low', status: 422 },
        { status: 422, statusText: 'Unprocessable' },
      );
    fixture.detectChanges();

    expect(root.querySelector('[role="alert"]')?.textContent).toContain('Too low');
  });

  it('shows skeleton rows under the generic title while the account loads', () => {
    const fixture = mount();
    const root = fixture.nativeElement as HTMLElement;
    expect(groupTitles(root)).toEqual(['Account details']);
    expect(root.querySelector('app-skeleton')).not.toBeNull();
    expect(root.querySelector('app-spinner')).toBeNull();
    ctrl.expectOne('https://api.test/api/admin/users/7').flush(detail);
  });
});
