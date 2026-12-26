import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { Subject, of } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import {
  DIGEST_WRITER,
  DigestConfig,
  DigestImageCheckResult,
} from '../../core/preferences/digest-writer';
import { DigestService } from '../../core/preferences/digest.service';
import { DigestImageCheck } from './digest-image-check.service';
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
        imageDelivery: 'embedded',
        imageBaseUrl: null,
        imageBaseUrlDefault: 'https://reader.example.com',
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
    ...overrides,
  };
}

function userWithDigest(digest: Partial<DigestConfig>, overrides: Partial<CurrentUser> = {}) {
  const { preferences } = user();
  return user({
    preferences: { ...preferences, digest: { ...preferences.digest, ...digest } },
    ...overrides,
  });
}

describe('DigestScheduleComponent', () => {
  let resendVerification: jest.Mock;
  let write: jest.Mock;
  let checkImageAddress: jest.Mock;
  let checks: Subject<DigestImageCheckResult>[];
  let digest: DigestService;

  function mount(signedInUser: CurrentUser) {
    TestBed.resetTestingModule();
    resendVerification = jest.fn().mockReturnValue(of(undefined));
    write = jest.fn().mockReturnValue(of(true));
    checks = [];
    checkImageAddress = jest.fn(() => {
      const check = new Subject<DigestImageCheckResult>();
      checks.push(check);
      return check;
    });
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: AuthService, useValue: { user: signal(signedInUser), resendVerification } },
        { provide: DIGEST_WRITER, useValue: { write, checkImageAddress } },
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

    it.each([
      ['digest-cadence', en.settings.emailDigest.cadence],
      ['digest-format', en.settings.emailDigest.format],
      ['digest-send-hour', en.settings.emailDigest.sendHour],
      ['digest-weekday', en.settings.emailDigest.weekday],
    ])('names the select by its row title (%s)', (testId, title) => {
      const fixture = mount(userWithDigest({ cadence: 'weekly' }));
      const select = (fixture.nativeElement as HTMLElement).querySelector<HTMLSelectElement>(
        `[data-testid="${testId}"]`,
      )!;

      expect(Array.from(select.labels).map((label) => label.textContent)).toEqual([title]);
    });

    it('says so when a change could not be saved, until one is', () => {
      const fixture = mount(user());
      const banner = () =>
        (fixture.nativeElement as HTMLElement).querySelector('app-error-banner')?.textContent;
      expect(banner()).toBeUndefined();

      write.mockReturnValue(of(false));
      digest.setSendHour(20);
      fixture.detectChanges();
      expect(banner()).toContain(en.settings.scrapingSaveFailed);

      write.mockReturnValue(of(true));
      digest.setSendHour(21);
      fixture.detectChanges();
      expect(banner()).toBeUndefined();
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

  describe('images', () => {
    let fixture: ReturnType<typeof mount>;

    const LINKED: Partial<DigestConfig> = { imageDelivery: 'linked' };
    const texts = en.settings.emailDigest;

    const control = <T extends HTMLElement>(testId: string): T | null =>
      (fixture.nativeElement as HTMLElement).querySelector<T>(`[data-testid="${testId}"]`);
    const images = () => control<HTMLSelectElement>('digest-images');
    const address = () => control<HTMLInputElement>('digest-image-address');
    const status = () => control('digest-image-check')?.textContent?.trim();
    const callout = () => control('digest-image-check')!.querySelector('.callout');
    const warning = () => control('digest-image-check')!.querySelector('app-warning-box');
    const alert = () =>
      (fixture.nativeElement as HTMLElement).querySelector('[role="alert"]')?.textContent?.trim();
    const controlOrder = () =>
      Array.from(
        (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>('select, input'),
      ).map((element) => element.dataset['testid']);

    function choose(testId: string, value: string): void {
      const select = control<HTMLSelectElement>(testId)!;
      select.value = value;
      select.dispatchEvent(new Event('change'));
      fixture.detectChanges();
    }

    function type(value: string): void {
      address()!.value = value;
      address()!.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    }

    function enter(value: string): void {
      type(value);
      address()!.dispatchEvent(new Event('change'));
      fixture.detectChanges();
    }

    function finish(check: Subject<DigestImageCheckResult>, result: DigestImageCheckResult): void {
      check.next(result);
      fixture.detectChanges();
    }

    describe('where they come from', () => {
      it('is chosen directly under the format, for HTML', () => {
        fixture = mount(user());

        expect(controlOrder().slice(2)).toEqual([
          'digest-format',
          'digest-images',
          'digest-send-hour',
        ]);
        expect(images()!.value).toBe('embedded');
        expect(images()!.labels![0].textContent).toBe(texts.images);
        expect(Array.from(images()!.options).map((option) => option.text.trim())).toEqual([
          'In the email',
          'From the server',
        ]);
      });

      it('is no question for plain text', () => {
        fixture = mount(userWithDigest({ format: 'text', imageDelivery: 'linked' }));

        expect(images()).toBeNull();
        expect(address()).toBeNull();
      });

      it('is written when changed', () => {
        fixture = mount(user());

        choose('digest-images', 'linked');

        expect(write).toHaveBeenCalledTimes(1);
        expect(write).toHaveBeenCalledWith(expect.objectContaining({ imageDelivery: 'linked' }));
      });

      it('cannot be changed while the address is unverified', () => {
        fixture = mount(userWithDigest(LINKED, { emailVerified: false }));

        expect(images()!.disabled).toBe(true);
        expect(address()!.disabled).toBe(true);
      });

      it('is kept over a switch to plain text and back', () => {
        fixture = mount(userWithDigest(LINKED));

        choose('digest-format', 'text');
        choose('digest-format', 'html');

        expect(images()!.value).toBe('linked');
        expect(digest.imageDelivery()).toBe('linked');
      });
    });

    describe('their address', () => {
      it('is asked for directly under the choice, only for images from the server', () => {
        fixture = mount(user());
        expect(address()).toBeNull();

        choose('digest-images', 'linked');

        expect(controlOrder().slice(3)).toEqual([
          'digest-images',
          'digest-image-address',
          'digest-send-hour',
        ]);
        expect(address()!.labels![0].textContent).toBe(texts.imageAddress);
      });

      it('shows the default address while it is empty', () => {
        fixture = mount(userWithDigest(LINKED));

        expect(address()!.value).toBe('');
        expect(address()!.placeholder).toBe('https://reader.example.com');
      });

      it('is written when the field is left', () => {
        fixture = mount(userWithDigest(LINKED));

        type('https://images.example.com');
        expect(write).not.toHaveBeenCalled();
        enter('https://images.example.com');

        expect(write).toHaveBeenCalledTimes(1);
        expect(write).toHaveBeenCalledWith(
          expect.objectContaining({ imageBaseUrl: 'https://images.example.com' }),
        );
      });

      it.each(['', '  '])('is written as none when left empty (%j)', (empty) => {
        fixture = mount(userWithDigest({ ...LINKED, imageBaseUrl: 'https://images.example.com' }));

        enter(empty);

        expect(write).toHaveBeenCalledTimes(1);
        expect(write).toHaveBeenCalledWith(expect.objectContaining({ imageBaseUrl: null }));
      });

      it('shows the address as it was saved', () => {
        fixture = mount(userWithDigest(LINKED));

        enter('https://images.example.com/reader//');

        expect(digest.imageBaseUrl()).toBe('https://images.example.com/reader');
        expect(address()!.value).toBe('https://images.example.com/reader');
      });

      it.each(['https://images.example.com', 'https://images.example.com/'])(
        'is not written again when unchanged (%s)',
        (unchanged) => {
          fixture = mount(
            userWithDigest({ ...LINKED, imageBaseUrl: 'https://images.example.com' }),
          );

          enter(unchanged);

          expect(write).not.toHaveBeenCalled();
          expect(checkImageAddress).not.toHaveBeenCalled();
          expect(address()!.value).toBe('https://images.example.com');
        },
      );

      it.each([
        'images.example.com',
        'ftp://example.com',
        'https://example.com/?view=all',
        'https://example.com/#x',
        'https://user:pass@example.com',
      ])('is refused when the server would refuse it (%s)', (invalid) => {
        fixture = mount(userWithDigest(LINKED));

        enter(invalid);

        expect(alert()).toBe(texts.imageAddressInvalid);
        expect(address()!.getAttribute('aria-invalid')).toBe('true');
        expect(address()!.value).toBe(invalid);
        expect(write).not.toHaveBeenCalled();
        expect(checkImageAddress).not.toHaveBeenCalled();
      });

      it('loses its error once it is corrected', () => {
        fixture = mount(userWithDigest(LINKED));
        enter('images.example.com');

        type('https://images.example.com');

        expect(alert()).toBeUndefined();
        expect(address()!.getAttribute('aria-invalid')).toBe('false');
      });

      it('shows no error before the field is left', () => {
        fixture = mount(userWithDigest(LINKED));

        type('https:');

        expect(alert()).toBeUndefined();
      });
    });

    describe('the check of their address', () => {
      it('does not run when the page opens', () => {
        fixture = mount(userWithDigest({ ...LINKED, imageBaseUrl: 'https://images.example.com' }));

        expect(checkImageAddress).not.toHaveBeenCalled();
        expect(status()).toBe('');
      });

      it.each([null, 'https://images.example.com'])(
        'runs once for the current address when the server is chosen (%s)',
        (imageBaseUrl) => {
          fixture = mount(userWithDigest({ imageBaseUrl }));

          choose('digest-images', 'linked');

          expect(checkImageAddress.mock.calls).toEqual([[imageBaseUrl]]);
        },
      );

      it.each([
        ['https://new.example.com', 'https://new.example.com'],
        ['', null],
      ])('runs once for a new address (%j)', (entered, imageBaseUrl) => {
        fixture = mount(userWithDigest({ ...LINKED, imageBaseUrl: 'https://old.example.com' }));

        enter(entered);

        expect(checkImageAddress.mock.calls).toEqual([[imageBaseUrl]]);
      });

      it('does not wait for the address to be saved', () => {
        fixture = mount(userWithDigest(LINKED));
        write.mockReturnValue(new Subject<boolean>());

        enter('https://images.example.com');

        expect(checkImageAddress).toHaveBeenCalledTimes(1);
      });

      it('disables nothing while it runs', () => {
        fixture = mount(user());

        choose('digest-images', 'linked');

        expect(status()).toContain(texts.imageCheck.running);
        expect((fixture.nativeElement as HTMLElement).querySelector(':disabled')).toBeNull();
      });

      it.each<DigestImageCheckResult>([
        'works',
        'not_public',
        'no_answer',
        'wrong_answer',
        'failed',
      ])('says so while it runs, then its result (%s)', (result) => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        expect(control('digest-image-check')!.getAttribute('role')).toBe('status');
        expect(status()).toContain(texts.imageCheck.running);

        finish(checks[0], result);

        expect(status()).toContain(texts.imageCheck[result]);
        expect(status()).not.toContain(texts.imageCheck.running);
      });

      it('confirms an address that works', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        expect(callout()).not.toBeNull();
        expect(warning()).toBeNull();

        finish(checks[0], 'works');

        expect(callout()!.querySelector('app-icon')!.textContent!.trim()).toBe('check_circle');
        expect(warning()).toBeNull();
      });

      it.each<DigestImageCheckResult>(['not_public', 'no_answer', 'wrong_answer', 'failed'])(
        'warns of an address that may not work (%s)',
        (result) => {
          fixture = mount(user());
          choose('digest-images', 'linked');

          finish(checks[0], result);

          expect(warning()!.textContent).toContain(texts.imageCheck[result]);
          expect(warning()!.querySelector('.warning-glyph')).not.toBeNull();
          expect(callout()).toBeNull();
        },
      );

      describe('again', () => {
        const again = () =>
          control('digest-image-check-again')?.querySelector<HTMLButtonElement>('button') ?? null;

        it.each<[DigestImageCheckResult, string | null]>([
          ['not_public', 'https://images.example.com'],
          ['no_answer', 'https://images.example.com'],
          ['wrong_answer', 'https://images.example.com'],
          ['failed', 'https://images.example.com'],
          ['failed', null],
        ])('checks the saved address once and saves nothing (%s, %s)', (result, imageBaseUrl) => {
          fixture = mount(userWithDigest({ imageBaseUrl }));
          choose('digest-images', 'linked');
          finish(checks[0], result);
          write.mockClear();
          checkImageAddress.mockClear();
          expect(again()!.textContent!.trim()).toBe(texts.imageCheckAgain);

          again()!.click();
          fixture.detectChanges();

          expect(checkImageAddress.mock.calls).toEqual([[imageBaseUrl]]);
          expect(write).not.toHaveBeenCalled();
          expect(status()).toContain(texts.imageCheck.running);
        });

        it('leaves the focus on the status once the button is gone', () => {
          fixture = mount(userWithDigest({ imageBaseUrl: null }));
          choose('digest-images', 'linked');
          finish(checks[0], 'no_answer');
          again()!.focus();

          again()!.click();
          fixture.detectChanges();

          expect(again()).toBeNull();
          expect(document.activeElement).toBe(control('digest-image-check'));
        });

        it('is offered neither while a check runs nor for an address that works', () => {
          fixture = mount(user());
          choose('digest-images', 'linked');
          expect(again()).toBeNull();

          finish(checks[0], 'works');

          expect(again()).toBeNull();
        });

        it('is disabled together with the field', () => {
          fixture = mount(userWithDigest(LINKED, { emailVerified: false }));
          fixture.debugElement.injector.get(DigestImageCheck).start(null);
          finish(checks[0], 'failed');

          expect(address()!.disabled).toBe(true);
          expect(again()!.disabled).toBe(true);
        });
      });

      it('drops the result of a check that a newer one replaced', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        enter('https://images.example.com');

        finish(checks[0], 'wrong_answer');
        expect(status()).toContain(texts.imageCheck.running);

        finish(checks[1], 'works');
        expect(status()).toContain(texts.imageCheck.works);
      });

      it('shows its result only beside the address it is about', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        enter('https://images.example.com');
        finish(checks[1], 'works');

        type('https://images.example.co');
        expect(status()).toBe('');

        type('https://images.example.com');
        expect(status()).toContain(texts.imageCheck.works);
      });

      it('does not bring an old result back when a refused address is being corrected', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        finish(checks[0], 'works');
        enter('images.example.com');

        type('https://i');

        expect(alert()).toBeUndefined();
        expect(status()).toBe('');
      });

      it('hides its result while the field holds an address that is refused', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        finish(checks[0], 'works');

        enter('images.example.com');

        expect(status()).toBe('');
      });

      it('leaves no result behind once the images are in the email', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');
        finish(checks[0], 'works');

        choose('digest-images', 'embedded');
        expect(control('digest-image-check')).toBeNull();
        digest.setImageDelivery('linked');
        fixture.detectChanges();

        expect(status()).toBe('');
      });

      it('drops a running check once the images are in the email', () => {
        fixture = mount(user());
        choose('digest-images', 'linked');

        choose('digest-images', 'embedded');

        expect(checks[0].observed).toBe(false);
      });
    });
  });
});
