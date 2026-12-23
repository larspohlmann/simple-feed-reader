import { TestBed } from '@angular/core/testing';
import { WritableSignal, signal } from '@angular/core';
import { provideRouter } from '@angular/router';
import { of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import { DigestService } from '../../core/preferences/digest.service';
import { DigestTestMailResult } from '../../core/preferences/digest-writer';
import { FollowedStoriesStore } from '../../reader/state/followed-stories.store';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { savedSearch } from '../../../testing/saved-search-testing';
import { SavedSearchDto } from '../../reader/models';
import { FollowedStoryDto } from '../../reader/trending/trending.models';
import { EmailSectionComponent } from './email-section.component';
import en from '../../../../public/i18n/en.json';
import { SHARING_EVERYTHING } from '../../core/preferences/sharing';

interface SavedSearchesStoreStub {
  savedSearches: WritableSignal<readonly SavedSearchDto[]>;
  hasLoaded: WritableSignal<boolean>;
  reloadIfStale: jest.Mock;
}

interface FollowedStoriesStoreStub {
  stories: WritableSignal<readonly FollowedStoryDto[]>;
  hasLoaded: WritableSignal<boolean>;
  reloadIfStale: jest.Mock;
}

function followedStory(includeInDigest: boolean): FollowedStoryDto {
  return {
    id: 1,
    headline: 'A story',
    unreadCount: 0,
    newCount: 0,
    quiet: false,
    lastJoinedAt: '2026-01-01T00:00:00Z',
    includeInDigest,
  };
}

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

describe('EmailSectionComponent', () => {
  let resendVerification: jest.Mock;
  let digest: DigestService;
  let searchesStub: SavedSearchesStoreStub;
  let storiesStub: FollowedStoriesStoreStub;

  function mount(
    signedInUser: CurrentUser,
    searches: readonly SavedSearchDto[] = [],
    stories: readonly FollowedStoryDto[] = [],
  ) {
    TestBed.resetTestingModule();
    resendVerification = jest.fn().mockReturnValue(of(undefined));
    searchesStub = {
      savedSearches: signal(searches),
      hasLoaded: signal(true),
      reloadIfStale: jest.fn(),
    };
    storiesStub = {
      stories: signal(stories),
      hasLoaded: signal(true),
      reloadIfStale: jest.fn(),
    };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideRouter([]),
        { provide: AuthService, useValue: { user: signal(signedInUser), resendVerification } },
        { provide: SavedSearchesStore, useValue: searchesStub },
        { provide: FollowedStoriesStore, useValue: storiesStub },
      ],
    });
    digest = TestBed.inject(DigestService);
    digest.adopt(signedInUser);
    const fixture = TestBed.createComponent(EmailSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  describe('mail disabled on this instance', () => {
    it('shows the disabled box and no interactive controls', () => {
      const fixture = mount(user({ mail: { enabled: false } }));
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).toContain(en.settings.email.mailDisabled);
      expect(element.querySelector('app-toggle')).toBeNull();
      expect(element.querySelector('select')).toBeNull();
      expect(element.querySelector('button')).toBeNull();
    });
  });

  describe('unverified address', () => {
    it('shows the resend button and disabled controls', () => {
      const fixture = mount(user({ mail: { enabled: true }, emailVerified: false }));
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).toContain(en.settings.email.unverified);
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
        button.textContent?.includes(en.settings.email.resend),
      );

      (resend as HTMLButtonElement).click();

      expect(resendVerification).toHaveBeenCalledTimes(1);
    });
  });

  describe('ready', () => {
    it('shows no box and an enabled master toggle, cadence and hour', () => {
      const fixture = mount(user());
      const element = fixture.nativeElement as HTMLElement;

      expect(element.textContent).not.toContain(en.settings.email.mailDisabled);
      expect(element.textContent).not.toContain(en.settings.email.unverified);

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

  describe('nothing-included note', () => {
    function note(element: HTMLElement): HTMLElement | null {
      return element.querySelector('[data-testid="nothing-included"]');
    }

    it('says nothing is included when neither a search nor a story is', () => {
      const element = mount(
        user(),
        [savedSearch({ includeInDigest: false })],
        [followedStory(false)],
      ).nativeElement as HTMLElement;

      expect(note(element)?.textContent).toContain(en.settings.email.nothingIncluded);
      expect(note(element)?.querySelector('a')?.getAttribute('href')).toBe(
        '/settings/saved-searches',
      );
    });

    it('points to the sidebar menus only while the digest is on, as they hide the switch otherwise', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: false })]);
      const element = fixture.nativeElement as HTMLElement;
      const { includeFromSidebar } = en.settings.email;
      expect(note(element)?.textContent).not.toContain(includeFromSidebar);

      digest.setEnabled(true);
      fixture.detectChanges();

      expect(note(element)?.textContent).toContain(includeFromSidebar);
    });

    it('says the same when the user has no saved searches', () => {
      const element = mount(user(), []).nativeElement as HTMLElement;

      expect(note(element)?.textContent).toContain(en.settings.email.nothingIncluded);
      expect(note(element)?.querySelector('a')?.getAttribute('href')).toBe(
        '/settings/saved-searches',
      );
      expect(
        (element.querySelector('[data-testid="test-mail-send"] button') as HTMLButtonElement)
          .disabled,
      ).toBe(true);
    });

    it('is absent when a search is included', () => {
      const element = mount(user(), [savedSearch({ includeInDigest: true })])
        .nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
    });

    it('is absent when only a followed story is included', () => {
      const element = mount(
        user(),
        [savedSearch({ includeInDigest: false })],
        [followedStory(true)],
      ).nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
      expect(
        (element.querySelector('[data-testid="test-mail-send"] button') as HTMLButtonElement)
          .disabled,
      ).toBe(false);
    });

    it('is absent while the saved searches have not loaded', () => {
      const fixture = mount(user(), []);
      searchesStub.hasLoaded.set(false);
      fixture.detectChanges();

      expect(note(fixture.nativeElement as HTMLElement)).toBeNull();
    });

    it('is absent while the followed stories have not loaded', () => {
      const fixture = mount(user(), []);
      storiesStub.hasLoaded.set(false);
      fixture.detectChanges();

      expect(note(fixture.nativeElement as HTMLElement)).toBeNull();
    });

    it('leaves the master toggle as the only toggle on the page', () => {
      const element = mount(user(), [savedSearch({ id: 1 }), savedSearch({ id: 2, term: 'rust' })])
        .nativeElement as HTMLElement;

      expect(element.querySelectorAll('app-toggle').length).toBe(1);
    });

    it('loads both stores on mount', () => {
      mount(user(), []);

      expect(searchesStub.reloadIfStale).toHaveBeenCalledTimes(1);
      expect(storiesStub.reloadIfStale).toHaveBeenCalledTimes(1);
    });
  });

  describe('test-mail row', () => {
    function daysInput(element: HTMLElement): HTMLInputElement {
      return element.querySelector('[data-testid="test-mail-days"]') as HTMLInputElement;
    }

    function sendButton(element: HTMLElement): HTMLButtonElement {
      return element.querySelector('[data-testid="test-mail-send"] button') as HTMLButtonElement;
    }

    it('defaults the days input to 7, with a 1-30 range', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      const element = fixture.nativeElement as HTMLElement;
      const input = daysInput(element);

      expect(input.value).toBe('7');
      expect(input.min).toBe('1');
      expect(input.max).toBe('30');
    });

    it('disables the send button when no saved search is included', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: false })]);
      const element = fixture.nativeElement as HTMLElement;

      expect(sendButton(element).disabled).toBe(true);
    });

    it('enables the send button once a search is included', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      const element = fixture.nativeElement as HTMLElement;

      expect(sendButton(element).disabled).toBe(false);
    });

    it('sends the chosen number of days', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      const element = fixture.nativeElement as HTMLElement;
      const sendTest = jest.spyOn(digest, 'sendTest').mockReturnValue(of('sent'));

      const input = daysInput(element);
      input.value = '14';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();
      sendButton(element).click();
      fixture.detectChanges();

      expect(sendTest).toHaveBeenCalledWith(14);
    });

    it('flags an out-of-range day count and blocks the send', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      const element = fixture.nativeElement as HTMLElement;

      const input = daysInput(element);
      input.value = '60';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(input.getAttribute('aria-invalid')).toBe('true');
      expect(sendButton(element).disabled).toBe(true);
      expect(element.textContent).toContain('Choose between');
    });

    it('clears the error and re-enables the send once the day count is back in range', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      const element = fixture.nativeElement as HTMLElement;
      const input = daysInput(element);

      input.value = '60';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();
      input.value = '20';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(input.getAttribute('aria-invalid')).toBe('false');
      expect(sendButton(element).disabled).toBe(false);
    });

    it('shows a confirmation on a successful send', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('sent' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      expect(element.textContent).toContain(en.settings.email.testMailSent);
    });

    it('shows the nothing-to-send message when the result is empty', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('empty' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      expect(element.textContent).toContain(en.settings.email.testMailEmpty);
    });

    it('shows the rate-limit message on a 429', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('rateLimited' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      expect(element.textContent).toContain(en.settings.email.testMailRateLimited);
    });

    it('never throws when the caller observable errors', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      jest.spyOn(digest, 'sendTest').mockReturnValue(throwError(() => new Error('boom')));
      const element = fixture.nativeElement as HTMLElement;

      expect(() => {
        sendButton(element).click();
        fixture.detectChanges();
      }).not.toThrow();
    });

    it('styles a failed send as an error, not the neutral info callout', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('failed' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      const result = element.querySelector('[data-testid="test-mail-result"]') as HTMLElement;
      expect(result.classList).toContain('callout--error');
      expect(result.classList).not.toContain('callout--success');
    });

    it('styles a successful send as success', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('sent' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      const result = element.querySelector('[data-testid="test-mail-result"]') as HTMLElement;
      expect(result.classList).toContain('callout--success');
      expect(result.classList).not.toContain('callout--error');
    });
  });
});
