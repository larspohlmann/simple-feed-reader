import { Component, signal } from '@angular/core';
import { fakeAsync, TestBed, tick } from '@angular/core/testing';
import { provideLocationMocks } from '@angular/common/testing';
import { Router, provideRouter } from '@angular/router';
import { provideFeatureCountStubs } from '../../testing/feature-count-testing';
import { provideTranslocoTesting } from '../../testing/transloco-testing';
import { AuthService } from '../core/auth/auth.service';
import { ReaderLocationService } from '../core/auth/reader-location.service';
import { VersionService } from '../core/version.service';
import { LayoutService } from '../reader/layout.service';
import { ConnectivityService } from '../offline/connectivity.service';
import { SubscriptionsStore } from '../reader/state/subscriptions.store';
import { MailHealthStore } from './admin/mail/mail-health.store';
import { SettingsShellComponent } from './settings-shell.component';

@Component({ template: '' })
class BlankComponent {}

describe('SettingsShellComponent', () => {
  const isWide = signal(true);
  const offline = signal(false);

  function mount() {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideRouter([
          { path: 'settings', children: [{ path: '**', component: BlankComponent }] },
        ]),
        { provide: LayoutService, useValue: { isWide } },
        { provide: ConnectivityService, useValue: { offline } },
        {
          provide: AuthService,
          useValue: { user: () => null, isAdmin: () => false },
        },
      ],
    }).overrideComponent(SettingsShellComponent, {
      set: { imports: [], template: '<h1>Settings</h1>', schemas: [] },
    });
    const fixture = TestBed.createComponent(SettingsShellComponent);
    fixture.detectChanges();
    return fixture;
  }

  beforeEach(() => {
    sessionStorage.clear();
    isWide.set(true);
    offline.set(false);
  });

  async function goTo(url: string) {
    await TestBed.inject(Router).navigateByUrl(url);
  }

  it('leads back to the saved list from a section on desktop', async () => {
    const fixture = mount();
    TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl('/?tag=5');
    await goTo('/settings/preferences');
    expect(fixture.componentInstance.backTarget()).toBe('/?tag=5');
  });

  it('leads back to the saved article from a section on desktop', async () => {
    const fixture = mount();
    TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl(
      '/?tag=5&entry=12-saved-article',
    );
    await goTo('/settings/preferences');
    expect(fixture.componentInstance.backTarget()).toBe('/?tag=5&entry=12-saved-article');
  });

  describe('offline', () => {
    beforeEach(() => offline.set(true));

    it('leads to Kept instead of a list that needs the server', async () => {
      const fixture = mount();
      TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl('/?tag=5');
      await goTo('/settings/preferences');
      expect(fixture.componentInstance.backTarget()).toBe('/?view=kept');
    });

    it('leads to Kept when no reader location is saved', async () => {
      const fixture = mount();
      await goTo('/settings/preferences');
      expect(fixture.componentInstance.backTarget()).toBe('/?view=kept');
    });

    it('keeps a saved place within Kept', async () => {
      const fixture = mount();
      TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl(
        '/?view=kept&label=7&entry=12-saved-article',
      );
      await goTo('/settings/preferences');
      expect(fixture.componentInstance.backTarget()).toBe(
        '/?view=kept&label=7&entry=12-saved-article',
      );
    });

    it('still steps back to the hub from a section on mobile', async () => {
      isWide.set(false);
      const fixture = mount();
      await goTo('/settings/preferences');
      expect(fixture.componentInstance.backTarget()).toBe('/settings');
    });
  });

  it('falls back to the reader root when no reader location is saved', async () => {
    const fixture = mount();
    await goTo('/settings/preferences');
    expect(fixture.componentInstance.backTarget()).toBe('/');
  });

  it('leads back to the hub from a section on mobile', async () => {
    isWide.set(false);
    const fixture = mount();
    await goTo('/settings/preferences');
    expect(fixture.componentInstance.backTarget()).toBe('/settings');
    expect(fixture.componentInstance.backLabelKey()).toBe('settings.title');
  });

  it('leads back to the reader from the hub on mobile', async () => {
    isWide.set(false);
    const fixture = mount();
    TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl('/?view=unread');
    await goTo('/settings');
    expect(fixture.componentInstance.backTarget()).toBe('/?view=unread');
  });

  it('flags the wide sections', async () => {
    const fixture = mount();
    await goTo('/settings/admin/catalog');
    expect(fixture.componentInstance.wideSection()).toBe(true);
    await goTo('/settings/preferences');
    expect(fixture.componentInstance.wideSection()).toBe(false);
  });
});

describe('SettingsShellComponent reader return link', () => {
  const isWide = signal(true);

  beforeEach(() => {
    sessionStorage.clear();
    TestBed.configureTestingModule({
      imports: [SettingsShellComponent, provideTranslocoTesting()],
      providers: [
        provideRouter([
          { path: '', component: BlankComponent },
          { path: 'settings', children: [{ path: '**', component: BlankComponent }] },
        ]),
        provideLocationMocks(),
        { provide: LayoutService, useValue: { isWide } },
        { provide: ConnectivityService, useValue: { offline: signal(false) } },
        {
          provide: AuthService,
          useValue: { user: () => ({ id: 1 }), isAdmin: () => false },
        },
        { provide: SubscriptionsStore, useValue: { unhealthyCount: () => 0 } },
        provideFeatureCountStubs(),
        { provide: MailHealthStore, useValue: { failureCount: () => 0, refresh: () => undefined } },
        {
          provide: VersionService,
          useValue: { load: jest.fn(), updateAvailable: signal(false), latest: signal(null) },
        },
      ],
    });
  });

  it.each(['/?tag=5#reader-position', '/?tag=5&entry=12-saved-article#comments'])(
    'renders and follows the complete saved reader URL %s',
    fakeAsync((savedReaderUrl: string) => {
      const fixture = TestBed.createComponent(SettingsShellComponent);
      const router = TestBed.inject(Router);
      const readerLocation = TestBed.inject(ReaderLocationService);
      readerLocation.rememberAttemptedReaderUrl(savedReaderUrl);

      router.navigateByUrl('/settings/preferences');
      tick();
      fixture.detectChanges();

      const backLink = (fixture.nativeElement as HTMLElement).querySelector('a.back');
      expect(backLink?.getAttribute('href')).toBe(savedReaderUrl);

      backLink?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      tick();

      expect(router.url).toBe(savedReaderUrl);
    }),
  );
});
