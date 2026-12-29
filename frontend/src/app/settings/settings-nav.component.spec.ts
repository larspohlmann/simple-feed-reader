import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { provideFeatureCountStubs, stubOverdueTasks } from '../../testing/feature-count-testing';
import { provideTranslocoTesting } from '../../testing/transloco-testing';
import { AuthService } from '../core/auth/auth.service';
import { VersionService } from '../core/version.service';
import { SubscriptionsStore } from '../reader/state/subscriptions.store';
import { MailHealthStore } from './admin/mail/mail-health.store';
import { SettingsNavComponent } from './settings-nav.component';

describe('SettingsNavComponent', () => {
  const versionLoad = jest.fn();
  const mailRefresh = jest.fn();
  let overdueTasks: ReturnType<typeof stubOverdueTasks>;
  const user = signal<{ roles: string[] } | null>(null);

  afterEach(() => localStorage.clear());

  beforeEach(() => {
    versionLoad.mockReset();
    mailRefresh.mockReset();
    overdueTasks = stubOverdueTasks();
  });

  function mount(
    roles: string[] | null,
    options: {
      variant?: 'rail' | 'hub';
      unhealthyCount?: number;
      mailFailureCount?: number;
      updateAvailable?: boolean;
      overdueCount?: number;
    } = {},
  ) {
    user.set(roles === null ? null : { roles });
    overdueTasks.count.set(options.overdueCount ?? 0);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideRouter([{ path: '**', children: [] }]),
        provideFeatureCountStubs({ overdueTasks }),
        {
          provide: AuthService,
          useValue: { user, isAdmin: () => user()?.roles.includes('ROLE_ADMIN') ?? false },
        },
        {
          provide: SubscriptionsStore,
          useValue: { unhealthyCount: signal(options.unhealthyCount ?? 0) },
        },
        {
          provide: MailHealthStore,
          useValue: { failureCount: signal(options.mailFailureCount ?? 0), refresh: mailRefresh },
        },
        {
          provide: VersionService,
          useValue: {
            loadIfStale: versionLoad,
            updateAvailable: signal(options.updateAvailable ?? false),
            latest: signal(
              options.updateAvailable
                ? { version: 'v9.9.9', notesUrl: 'https://github.test/releases/tag/v9.9.9' }
                : null,
            ),
          },
        },
      ],
    });
    const fixture = TestBed.createComponent(SettingsNavComponent);
    fixture.componentRef.setInput('variant', options.variant ?? 'rail');
    fixture.detectChanges();
    return fixture;
  }

  function headers(root: HTMLElement): HTMLButtonElement[] {
    return [...root.querySelectorAll<HTMLButtonElement>('button.group-head')];
  }

  function header(root: HTMLElement, label: string): HTMLButtonElement {
    const found = headers(root).find((button) => button.textContent?.includes(label));
    if (found === undefined) throw new Error(`No group header ${label}`);
    return found;
  }

  function hrefs(root: HTMLElement): (string | null)[] {
    return [...root.querySelectorAll('a')].map((anchor) => anchor.getAttribute('href'));
  }

  it('shows the pinned entries and closed group headers for a plain user', () => {
    const root: HTMLElement = mount(['ROLE_USER']).nativeElement;
    expect(hrefs(root)).toEqual([
      '/settings/preferences',
      '/settings/appearance',
      '/settings/organise',
      '/settings/account',
    ]);
    expect(headers(root).length).toBe(4);
    for (const button of headers(root)) expect(button.getAttribute('aria-expanded')).toBe('false');
    expect(headers(root).some((button) => button.textContent?.includes('Admin'))).toBe(false);
  });

  it('keeps Info closed on the pinned Account page (#3131)', async () => {
    const fixture = mount(['ROLE_USER']);
    await TestBed.inject(Router).navigateByUrl('/settings/account');
    fixture.detectChanges();

    expect(header(fixture.nativeElement, 'Info').getAttribute('aria-expanded')).toBe('false');
  });

  it('opens a group on its header and shows its entries', () => {
    const fixture = mount(['ROLE_USER']);
    const root: HTMLElement = fixture.nativeElement;
    header(root, 'Feeds').click();
    fixture.detectChanges();

    const feeds = header(root, 'Feeds');
    expect(feeds.getAttribute('aria-expanded')).toBe('true');
    const list = root.querySelector(`#${feeds.getAttribute('aria-controls')}`);
    expect(list?.querySelectorAll('a').length).toBe(7);
  });

  it("shares a group's state between the rail and the hub", () => {
    user.set({ roles: ['ROLE_USER'] });
    const rail = mount(['ROLE_USER']);
    const hub = TestBed.createComponent(SettingsNavComponent);
    hub.componentRef.setInput('variant', 'hub');
    hub.detectChanges();

    header(hub.nativeElement, 'Feeds').click();
    rail.detectChanges();
    hub.detectChanges();

    expect(header(rail.nativeElement, 'Feeds').getAttribute('aria-expanded')).toBe('true');
    const ids = [rail, hub].flatMap((each) =>
      [...(each.nativeElement as HTMLElement).querySelectorAll('[id]')].map((node) => node.id),
    );
    expect(ids).toContain('settings-group-rail-feeds');
    expect(ids).toContain('settings-group-hub-feeds');
    expect(new Set(ids).size).toBe(ids.length);
  });

  it('opens the group of the page it lands on', async () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN']);
    await TestBed.inject(Router).navigateByUrl('/settings/admin/mail');
    fixture.detectChanges();

    const root: HTMLElement = fixture.nativeElement;
    expect(header(root, 'Admin').getAttribute('aria-expanded')).toBe('true');
    expect(hrefs(root)).toContain('/settings/admin/mail');
  });

  it('keeps a group the reader closed on the current page closed until the next navigation', async () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN']);
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/settings/admin/mail');
    fixture.detectChanges();
    const root: HTMLElement = fixture.nativeElement;
    expect(header(root, 'Admin').getAttribute('aria-expanded')).toBe('true');

    header(root, 'Admin').click();
    fixture.detectChanges();
    expect(header(root, 'Admin').getAttribute('aria-expanded')).toBe('false');

    await router.navigateByUrl('/settings/admin/about');
    fixture.detectChanges();
    expect(header(root, 'Admin').getAttribute('aria-expanded')).toBe('true');
  });

  it('rolls the admin badges up onto the closed Admin header', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN'], {
      mailFailureCount: 3,
      updateAvailable: true,
    });
    const root: HTMLElement = fixture.nativeElement;
    const admin = header(root, 'Admin');
    expect(admin.querySelector('.badge:not(.update)')?.textContent?.trim()).toBe('3');
    expect(admin.querySelector('.badge.update')?.textContent?.trim()).toBe('Update');

    admin.click();
    fixture.detectChanges();

    expect(header(root, 'Admin').querySelector('.badge')).toBeNull();
    expect(root.querySelector('a[href="/settings/admin/mail"] .badge')).not.toBeNull();
  });

  it('carries the variant as a host-level class', () => {
    const fixture = mount(['ROLE_USER'], { variant: 'hub' });
    expect(fixture.nativeElement.querySelector('nav').classList).toContain('hub');
  });

  it('keeps the Organise badge on the pinned entry', () => {
    const fixture = mount(['ROLE_USER'], { unhealthyCount: 2 });
    const links = [...fixture.nativeElement.querySelectorAll('a')] as HTMLAnchorElement[];
    const organise = links.find((anchor) => anchor.getAttribute('href') === '/settings/organise');
    const preferences = links.find(
      (anchor) => anchor.getAttribute('href') === '/settings/preferences',
    );
    expect(organise?.querySelector('.badge')?.textContent?.trim()).toBe('2');
    expect(preferences?.querySelector('.badge')).toBeNull();
  });

  it('renders no badge anywhere when there are no unhealthy feeds', () => {
    const fixture = mount(['ROLE_USER'], { unhealthyCount: 0 });
    expect(fixture.nativeElement.querySelector('.badge')).toBeNull();
  });

  it('badges the admin Outgoing mail entry with the mail-failure count for an admin', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN'], { mailFailureCount: 3 });
    header(fixture.nativeElement, 'Admin').click();
    fixture.detectChanges();
    const links = [...fixture.nativeElement.querySelectorAll('a')] as HTMLAnchorElement[];
    const mail = links.find((anchor) => anchor.getAttribute('href') === '/settings/admin/mail');
    expect(mail?.querySelector('.badge')?.textContent?.trim()).toBe('3');
  });

  it('shows no mail badge for a non-admin, even with a nonzero failure count', () => {
    const fixture = mount(['ROLE_USER'], { mailFailureCount: 3 });
    expect(fixture.nativeElement.querySelector('.badge')).toBeNull();
  });

  it('shows no mail badge for an admin with a zero failure count', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN'], { mailFailureCount: 0 });
    header(fixture.nativeElement, 'Admin').click();
    fixture.detectChanges();
    const links = [...fixture.nativeElement.querySelectorAll('a')] as HTMLAnchorElement[];
    const mail = links.find((anchor) => anchor.getAttribute('href') === '/settings/admin/mail');
    expect(mail?.querySelector('.badge')).toBeNull();
  });

  it('marks the Background tasks entry while tasks are behind (#3342)', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN'], { overdueCount: 19 });
    const root: HTMLElement = fixture.nativeElement;
    expect(header(root, 'Admin').querySelector('.warning-glyph')).not.toBeNull();

    header(root, 'Admin').click();
    fixture.detectChanges();

    const glyph = root.querySelector('a[href="/settings/admin/tasks"] .warning-glyph');
    expect(glyph?.getAttribute('role')).toBe('img');
    expect(glyph?.getAttribute('aria-label')).toBe('19 background tasks are behind');
    expect(root.querySelectorAll('.warning-glyph').length).toBe(1);
  });

  it('names a single task behind in the singular', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN'], { overdueCount: 1 });
    expect(
      header(fixture.nativeElement, 'Admin')
        .querySelector('.warning-glyph')
        ?.getAttribute('aria-label'),
    ).toBe('1 background task is behind');
  });

  it('marks nothing while no task is behind', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN']);
    header(fixture.nativeElement, 'Admin').click();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.warning-glyph')).toBeNull();
  });

  it('pills the About entry while an update is available', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN'], { updateAvailable: true });
    header(fixture.nativeElement, 'Admin').click();
    fixture.detectChanges();
    const about = (fixture.nativeElement as HTMLElement).querySelector(
      'a[href="/settings/admin/about"]',
    );
    const pill = about?.querySelector('.badge.update');
    expect(pill?.textContent?.trim()).toBe('Update');
    expect(pill?.getAttribute('aria-label')).toBe('Update available: version v9.9.9');
  });

  it('shows no pill when the running build is current', () => {
    const fixture = mount(['ROLE_USER', 'ROLE_ADMIN']);
    expect((fixture.nativeElement as HTMLElement).querySelector('.badge.update')).toBeNull();
  });

  it('asks for the version only for an admin, who alone sees the pill', () => {
    mount(['ROLE_USER']);
    expect(versionLoad).not.toHaveBeenCalled();
    TestBed.resetTestingModule();
    mount(['ROLE_USER', 'ROLE_ADMIN']);
    expect(versionLoad).toHaveBeenCalled();
  });

  it('shows the admin group once a cold-loaded admin arrives', () => {
    const fixture = mount(null);
    const adminHeader = () =>
      headers(fixture.nativeElement).find((button) => button.textContent?.includes('Admin'));
    expect(adminHeader()).toBeUndefined();

    user.set({ roles: ['ROLE_USER', 'ROLE_ADMIN'] });
    fixture.detectChanges();

    expect(adminHeader()).toBeDefined();
  });

  it('checks the version, mail health and overdue tasks once, when the user turns out to be an admin', () => {
    const fixture = mount(null);
    expect(versionLoad).not.toHaveBeenCalled();

    user.set({ roles: ['ROLE_USER', 'ROLE_ADMIN'] });
    fixture.detectChanges();
    user.set({ roles: ['ROLE_ADMIN'] });
    fixture.detectChanges();

    expect(versionLoad).toHaveBeenCalledTimes(1);
    expect(mailRefresh).toHaveBeenCalledTimes(1);
    expect(overdueTasks.reloadIfStale).toHaveBeenCalledTimes(1);
  });
});
