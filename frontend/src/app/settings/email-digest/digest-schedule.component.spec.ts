import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { of } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import { DigestService } from '../../core/preferences/digest.service';
import { DigestScheduleComponent } from './digest-schedule.component';
import en from '../../../../public/i18n/en.json';
import { SHARING_EVERYTHING } from '../../core/preferences/sharing';

function user(overrides: Partial<CurrentUser> = {}): CurrentUser {
  return {
    id: 1,
    email: 'me@x',
    roles: ['ROLE_USER'],
    status: 'active',
    createdAt: '2026-01-01T00:00:00Z',
    locale: 'en',
    trialEndsAt: null,
    preferences: {
      scrapeFallbackEnabled: false,
      digest: {
        enabled: false,
        cadence: 'daily',
        sendHour: 8,
        weekday: 1,
        format: 'html',
        timezone: 'Europe/Berlin',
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
    ...overrides,
  };
}

describe('DigestScheduleComponent', () => {
  let resendVerification: jest.Mock;
  let digest: DigestService;

  function mount(signedInUser: CurrentUser) {
    TestBed.resetTestingModule();
    resendVerification = jest.fn().mockReturnValue(of(undefined));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: AuthService, useValue: { user: signal(signedInUser), resendVerification } },
      ],
    });
    digest = TestBed.inject(DigestService);
    digest.adopt(signedInUser);
    const fixture = TestBed.createComponent(DigestScheduleComponent);
    fixture.detectChanges();
    return fixture;
  }

  describe('mail disabled on this instance', () => {
    it('shows the disabled box and no interactive controls', () => {
      const fixture = mount(user({ mail: { enabled: false } }));
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).toContain(en.settings.emailDigest.mailDisabled);
      expect(element.querySelector('app-toggle')).toBeNull();
      expect(element.querySelector('select')).toBeNull();
      expect(element.querySelector('button')).toBeNull();
    });
  });

  describe('unverified address', () => {
    it('shows the resend button and disabled controls', () => {
      const fixture = mount(user({ mail: { enabled: true }, emailVerified: false }));
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).toContain(en.settings.emailDigest.unverified);
      const toggle = element.querySelector('app-toggle input[type="checkbox"]') as HTMLInputElement;
      expect(toggle.disabled).toBe(true);
      const selects = Array.from(element.querySelectorAll('select')) as HTMLSelectElement[];
      expect(selects.length).toBeGreaterThan(0);
      for (const select of selects) expect(select.disabled).toBe(true);
    });

    it('calls the resend API exactly once when the resend button is clicked', () => {
      const fixture = mount(user({ mail: { enabled: true }, emailVerified: false }));
      const element = fixture.nativeElement as HTMLElement;
      const buttons = Array.from(element.querySelectorAll('button'));
      const resend = buttons.find((button) =>
        button.textContent?.includes(en.settings.emailDigest.resend),
      );

      (resend as HTMLButtonElement).click();

      expect(resendVerification).toHaveBeenCalledTimes(1);
    });
  });

  describe('ready', () => {
    it('shows no box and an enabled master toggle, cadence and hour', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).not.toContain(en.settings.emailDigest.mailDisabled);
      expect(element.textContent).not.toContain(en.settings.emailDigest.unverified);

      const toggle = element.querySelector('app-toggle input[type="checkbox"]') as HTMLInputElement;
      expect(toggle.disabled).toBe(false);

      const cadence = element.querySelector('[data-testid="digest-cadence"]') as HTMLSelectElement;
      const sendHour = element.querySelector(
        '[data-testid="digest-send-hour"]',
      ) as HTMLSelectElement;
      expect(cadence.disabled).toBe(false);
      expect(sendHour.disabled).toBe(false);
    });

    it('renders each send-hour option as a zero-padded clock time', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;

      const sendHour = element.querySelector(
        '[data-testid="digest-send-hour"]',
      ) as HTMLSelectElement;
      const eightAm = Array.from(sendHour.options).find((option) => option.value === '8');

      expect(eightAm?.textContent?.trim()).toBe('08:00');
    });

    it('shows the instance timezone adopted from the account next to the send hour', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).toContain('Europe/Berlin');
    });

    it('shows no weekday selector while cadence is daily', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;

      expect(element.querySelector('[data-testid="digest-weekday"]')).toBeNull();
    });

    it('shows the weekday selector once cadence is weekly', () => {
      const fixture = mount(user());
      digest.setCadence('weekly');
      fixture.detectChanges();

      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('[data-testid="digest-weekday"]')).not.toBeNull();
    });

    it('writes the master toggle through DigestService', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;
      const toggle = element.querySelector('app-toggle input[type="checkbox"]') as HTMLInputElement;

      toggle.click();
      fixture.detectChanges();

      expect(digest.enabled()).toBe(true);
    });

    it('writes the cadence when changed', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;
      const cadence = element.querySelector('[data-testid="digest-cadence"]') as HTMLSelectElement;

      cadence.value = 'weekly';
      cadence.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(digest.cadence()).toBe('weekly');
    });

    it('writes the send hour when changed', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;
      const sendHour = element.querySelector(
        '[data-testid="digest-send-hour"]',
      ) as HTMLSelectElement;

      sendHour.value = '20';
      sendHour.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(digest.sendHour()).toBe(20);
    });

    it('writes the weekday when changed', () => {
      const fixture = mount(user());
      digest.setCadence('weekly');
      fixture.detectChanges();

      const element = fixture.nativeElement as HTMLElement;
      const weekday = element.querySelector('[data-testid="digest-weekday"]') as HTMLSelectElement;
      weekday.value = '5';
      weekday.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(digest.weekday()).toBe(5);
    });
  });
});
