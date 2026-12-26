import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { API_BASE_URL } from '../../../core/api';
import { AuthService, CurrentUser } from '../../../core/auth/auth.service';
import { VersionService } from '../../../core/version.service';
import { LayoutService } from '../../layout.service';
import { SidebarFootComponent } from './sidebar-foot.component';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { buildVersion } from '../../../../environments/version';
import { releasePageUrl } from '../../../core/repository';
import { SHARING_EVERYTHING } from '../../../core/preferences/sharing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

const account = (trialEndsAt: string | null): CurrentUser => ({
  id: 1,
  email: 'me@x',
  roles: ['ROLE_USER'],
  status: 'active',
  createdAt: '2026-01-01T00:00:00Z',
  locale: 'en',
  trialEndsAt,
  preferences: {
    scrapeFallbackEnabled: false,
    digest: {
      enabled: false,
      cadence: 'daily',
      sendHour: 8,
      weekday: 1,
      format: 'html',
      imageDelivery: 'embedded',
      imageBaseUrl: null,
      imageBaseUrlDefault: 'https://reader.example.com',
      timezone: 'UTC',
    },
    passkeyOfferAnswered: true,
    magazineStyle: 'boxed',
    sidebarStyle: 'boxed',
    theme: 'graphite',
    handedness: 'right',
    readingWidth: 'standard',
    sharing: SHARING_EVERYTHING,
    trendingEnabled: true,
    confirmMarkRead: true,
    articleLinkMenu: false,
    hideShorts: false,
  },
  ai: {
    ready: false,
    model: null,
    capabilities: null,
    summaries: { available: false, model: null },
  },
  mail: { enabled: true },
  catalog: { hasEntries: true },
  emailVerified: true,
});

const inDays = (days: number): string => new Date(Date.now() + days * 86_400_000).toISOString();

function mount(
  over: Partial<{
    user: CurrentUser | null;
    coarse: boolean;
    organising: boolean;
    admin: boolean;
    offline: boolean;
  }> = {},
) {
  TestBed.configureTestingModule({
    imports: [SidebarFootComponent, provideTranslocoTesting()],
    providers: [
      provideRouter([]),
      provideHttpClient(),
      provideHttpClientTesting(),
      { provide: API_BASE_URL, useValue: 'https://api.test' },
      ...provideConnectivityForTest(signal(over.offline ?? false)),
      {
        provide: AuthService,
        useValue: {
          user: signal(over.user ?? account(null)),
          isAdmin: () => over.admin ?? false,
        },
      },
      {
        provide: LayoutService,
        useValue: { isCoarse: signal(over.coarse ?? false), isNarrow: signal(false) },
      },
    ],
  });
  const fixture = TestBed.createComponent(SidebarFootComponent);
  fixture.componentRef.setInput('organising', over.organising ?? false);
  fixture.detectChanges();
  return fixture;
}

describe('SidebarFootComponent', () => {
  it('shows the running build as a link to its GitHub release page', () => {
    const version = (mount().nativeElement as HTMLElement).querySelector('.version');

    expect(version?.textContent?.trim()).toBe(buildVersion.version);
    expect(version?.getAttribute('href')).toBe(releasePageUrl(buildVersion.version));
    expect(version?.getAttribute('target')).toBe('_blank');
  });

  it('shows an update badge linking to the release notes when an update is available', () => {
    const fixture = mount();
    const versions = TestBed.inject(VersionService);
    versions.latest.set({ version: 'v9.9.9', notesUrl: 'https://github.test/releases/tag/v9.9.9' });
    versions.updateAvailable.set(true);
    fixture.detectChanges();

    const badge = (fixture.nativeElement as HTMLElement).querySelector('.update-badge');
    expect(badge).not.toBeNull();
    expect(badge?.textContent).toContain('v9.9.9');
    expect(badge?.getAttribute('href')).toBe('https://github.test/releases/tag/v9.9.9');
    expect(badge?.getAttribute('target')).toBe('_blank');
    expect(badge?.getAttribute('rel')).toBe('noopener noreferrer');
  });

  it('sends an admin to the About page instead of the release notes', () => {
    const fixture = mount({ admin: true });
    const versions = TestBed.inject(VersionService);
    versions.latest.set({ version: 'v9.9.9', notesUrl: 'https://github.test/releases/tag/v9.9.9' });
    versions.updateAvailable.set(true);
    fixture.detectChanges();

    const badge = (fixture.nativeElement as HTMLElement).querySelector('.update-badge');
    expect(badge?.getAttribute('href')).toBe('/settings/admin/about');
    expect(badge?.getAttribute('target')).toBeNull();
    expect(badge?.getAttribute('aria-label')).toBe('Update available: version v9.9.9 — open About');
  });

  it('leads the version and feedback row with the update badge', () => {
    const fixture = mount();
    const versions = TestBed.inject(VersionService);
    versions.latest.set({ version: 'v9.9.9', notesUrl: 'https://github.test/releases/tag/v9.9.9' });
    versions.updateAvailable.set(true);
    fixture.detectChanges();

    const host = fixture.nativeElement as HTMLElement;
    const meta = host.querySelector('.meta');
    expect(host.querySelector('.update-badge')?.parentElement).toBe(meta);
    const order = ['update-badge', 'version', 'separator', 'feedback'];
    expect(
      Array.from(meta?.children ?? []).map((child) =>
        order.find((name) => child.classList.contains(name)),
      ),
    ).toEqual(order);
  });

  it('shows no update badge when the running build is current', () => {
    const fixture = mount();
    const versions = TestBed.inject(VersionService);
    versions.updateAvailable.set(false);
    versions.latest.set(null);
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('.update-badge')).toBeNull();
  });

  it('shows the trial countdown when a trial is active', () => {
    const element = mount({ user: account(inDays(5)) }).nativeElement.querySelector('.trial');
    expect(element?.textContent).toContain('5');
    // Five days is outside the "ending soon" window, so it is not emphasised.
    expect(element?.classList.contains('soon')).toBe(false);
  });

  it('emphasises the countdown in the last three days of the trial', () => {
    const element = mount({ user: account(inDays(2)) }).nativeElement.querySelector('.trial');
    expect(element?.classList.contains('soon')).toBe(true);
  });

  it('hides the trial countdown when there is no trial', () => {
    expect(mount({ user: account(null) }).nativeElement.querySelector('.trial')).toBeNull();
  });

  it('hides the trial countdown when the trial is already past', () => {
    expect(mount({ user: account(inDays(-1)) }).nativeElement.querySelector('.trial')).toBeNull();
  });

  it('hides the Organise switch on fine pointers', () => {
    expect(mount({ coarse: false }).nativeElement.querySelector('.organise')).toBeNull();
  });

  it('shows the Organise switch on coarse pointers and flips the model on click', () => {
    const fixture = mount({ coarse: true });
    const organiseSwitch = (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>(
      '.organise',
    )!;
    expect(organiseSwitch.getAttribute('role')).toBe('switch');
    expect(organiseSwitch.getAttribute('aria-checked')).toBe('false');

    organiseSwitch.click();
    fixture.detectChanges();

    expect(fixture.componentInstance.organising()).toBe(true);
    expect(organiseSwitch.getAttribute('aria-checked')).toBe('true');
  });

  it('hides the text size and brightness controls, view controls and trial line while organising', () => {
    const element = mount({ coarse: true, organising: true, user: account(inDays(5)) })
      .nativeElement as HTMLElement;
    expect(element.querySelector('app-text-size-control')).toBeNull();
    expect(element.querySelector('app-brightness-control')).toBeNull();
    expect(element.querySelector('app-view-controls')).toBeNull();
    expect(element.querySelector('.trial')).toBeNull();
    // The version link stays visible even while organising.
    expect(element.querySelector('.version')).not.toBeNull();
  });

  it('keeps the foot order: organise, text size, brightness, view controls, trial, meta', () => {
    const element = mount({ coarse: true, user: account(inDays(5)) }).nativeElement as HTMLElement;
    const order = Array.from(element.children).map((child) => child.classList[0]);
    expect(order).toEqual(['organise', 'text-size', 'brightness', 'controls', 'trial', 'meta']);
  });

  it('shows the text size and brightness controls on fine pointers too', () => {
    const element = mount({ coarse: false }).nativeElement as HTMLElement;
    expect(element.querySelector('app-text-size-control')).not.toBeNull();
    expect(element.querySelector('app-brightness-control')).not.toBeNull();
  });

  it('links Feedback to the public issue tracker in a new tab', () => {
    const feedback = (mount().nativeElement as HTMLElement).querySelector('.feedback');

    expect(feedback?.textContent?.trim()).toBe('Feedback');
    expect(feedback?.getAttribute('href')).toBe(
      'https://github.com/larspohlmann/simple-feed-reader/issues',
    );
    expect(feedback?.getAttribute('target')).toBe('_blank');
    expect(feedback?.getAttribute('rel')).toBe('noopener noreferrer');
  });

  it('disables the Organise switch offline, as organising writes to the server (#2830)', () => {
    const organise = (offline: boolean): HTMLButtonElement =>
      (mount({ coarse: true, offline }).nativeElement as HTMLElement).querySelector(
        'button.organise',
      )!;

    expect(organise(true).disabled).toBe(true);
    TestBed.resetTestingModule();
    expect(organise(false).disabled).toBe(false);
  });
});
