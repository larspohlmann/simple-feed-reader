import { TestBed } from '@angular/core/testing';
import { WritableSignal, signal } from '@angular/core';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import { DigestService } from '../../core/preferences/digest.service';
import { FollowedStoriesStore } from '../../reader/state/followed-stories.store';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { aFollowedStory } from '../../../testing/entry-testing';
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
    TestBed.inject(DigestService).adopt(signedInUser);
    const fixture = TestBed.createComponent(EmailSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  function testMail(element: HTMLElement): HTMLElement | null {
    return element.querySelector('app-digest-test-mail');
  }

  function sendButton(element: HTMLElement): HTMLButtonElement {
    return element.querySelector('[data-testid="test-mail-send"] button') as HTMLButtonElement;
  }

  describe('test mail part', () => {
    it('is shown while the digest is ready', () => {
      expect(testMail(mount(user()).nativeElement)).not.toBeNull();
    });

    it.each<[string, Partial<CurrentUser>]>([
      ['mail is off', { mail: { enabled: false } }],
      ['the address is unverified', { emailVerified: false }],
    ])('is hidden while %s', (_state, over) => {
      expect(testMail(mount(user(over)).nativeElement)).toBeNull();
    });
  });

  describe('nothing-included note', () => {
    function note(element: HTMLElement): HTMLElement | null {
      return element.querySelector('[data-testid="nothing-included"]');
    }

    it('says nothing is included when neither a search nor a story is', () => {
      const element = mount(user(), [savedSearch({ includeInDigest: false })], [aFollowedStory()])
        .nativeElement as HTMLElement;

      expect(note(element)?.textContent).toContain(en.settings.emailDigest.nothingIncluded);
    });

    it('says the same when the user has no saved searches', () => {
      const element = mount(user(), []).nativeElement as HTMLElement;

      expect(note(element)?.textContent).toContain(en.settings.emailDigest.nothingIncluded);
      expect(sendButton(element).disabled).toBe(true);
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
        [aFollowedStory({ includeInDigest: true })],
      ).nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
      expect(sendButton(element).disabled).toBe(false);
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

    it('disables the send button when no saved search is included', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: false })]);

      expect(sendButton(fixture.nativeElement).disabled).toBe(true);
    });

    it('enables the send button once a search is included', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);

      expect(sendButton(fixture.nativeElement).disabled).toBe(false);
    });

    it('disables the send button without a note while nothing is known yet', () => {
      const fixture = mount(user());
      searchesStub.hasLoaded.set(false);
      storiesStub.hasLoaded.set(false);
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
      expect(sendButton(element).disabled).toBe(true);
    });

    it('enables the send button while one list is missing and another has an included row', () => {
      const fixture = mount(user(), [savedSearch({ includeInDigest: true })]);
      storiesStub.hasLoaded.set(false);
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
      expect(sendButton(element).disabled).toBe(false);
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
});
