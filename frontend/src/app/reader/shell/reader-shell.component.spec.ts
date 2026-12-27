import { Location } from '@angular/common';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { PAGE_LEAD_REM } from './page-scroll-owner';
import { AddFeedDialogComponent } from '../feeds/add-feed/add-feed-dialog.component';
import { Dialog } from '@angular/cdk/dialog';
import { OverlayContainer } from '@angular/cdk/overlay';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { HttpErrorResponse, HttpRequest, provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import {
  ActivatedRoute,
  NavigationSkipped,
  NavigationSkippedCode,
  NavigationStart,
  Router,
  Event as RouterEvent,
  convertToParamMap,
  provideRouter,
} from '@angular/router';
import { By, Title } from '@angular/platform-browser';
import { BehaviorSubject, Subject, of, throwError } from 'rxjs';
import { ChangeDetectorRef, Provider, WritableSignal, signal } from '@angular/core';
import { API_BASE_URL } from '../../core/api';
import { TrendingWindowService } from '../trending/trending-window.service';
import { DigestService } from '../../core/preferences/digest.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import { LanguageService } from '../../core/i18n/language.service';
import { TokenStore } from '../../core/auth/token.store';
import { OnboardingSkip } from '../feeds/catalog/onboarding-skip';
import { ReaderShellComponent } from './reader-shell.component';
import { ListHeaderComponent } from '../list/list-header/list-header.component';
import { EntryListComponent } from '../list/entry-list/entry-list.component';
import { ListScrollMemory } from '../scroll/list-scroll-memory';
import {
  EntryDto,
  ReaderContent,
  SavedSearchDto,
  SavedSearchWire,
  UnreadTotalsDto,
} from '../models';
import { SIDEBAR_RELOAD_INTERVAL_MS } from '../state/sidebar-freshness';
import { PENDING_POLL_INTERVAL_MS } from './pending-entries-poll.service';
import { LinkReaderNavigation } from './link-reader-navigation.service';
import { linkParam } from '../query/link-param';
import { signedUrlOf } from '../link-card/link-card';
import { ReaderRouteState } from './reader-route-state.service';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { SubscriptionRows } from '../state/subscription-rows';
import { EntriesStore } from '../state/entries.store';
import { EntryRowCache } from '../state/entry-row-cache';
import { pickEntryState } from '../state/entry-state';
import { ListContext } from '../state/list-context';
import { StoryLayerComponent } from './story-layer/story-layer.component';
import { storyRootState } from '../trending/story';
import { SidebarComponent } from './sidebar/sidebar.component';
import { SidebarViewsComponent } from './sidebar/sidebar-views.component';
import { ReaderApi } from '../reader-api';
import { EntryBodyService } from '../article/content/entry-body.service';
import { Selection, isUnreadOnly } from '../query/query';
import { UnreadFilterService } from '../list/unread-filter.service';
import { ReaderHeaderComponent } from './header/reader-header.component';
import { RefreshService } from '../state/refresh.service';
import { LayoutService } from '../layout.service';
import { SidebarVisibilityService } from './sidebar-visibility.service';
import { ReadingLayout } from '../reading-layout.service';
import { ManageActions } from '../feeds/manage/manage-actions.service';
import { TagActions } from '../feeds/manage/tag-actions.service';
import { TagsStore } from '../state/tags.store';
import { DrawerSwipeDirective } from './drawer-swipe.directive';
import { RecommendationsService } from '../state/recommendations.service';
import { AiAvailabilityService } from '../../core/ai-availability.service';
import { SetupService } from '../../core/setup/setup.service';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { PasskeyOfferDialogComponent } from './passkey-offer-dialog.component';
import { refreshReport } from '../../../testing/refresh-report';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import {
  restorePageScroll,
  stubPageHeight,
  trackPageScrollTop,
} from '../../../testing/scroll-testing';
import {
  MockResizeObserver,
  installMockResizeObserver,
} from '../../../testing/resize-observer-testing';
import { LinkReaderComponent } from '../article/link-reader/link-reader.component';
import { ReaderViewComponent } from '../article/reader-view/reader-view.component';
import { RelatedTrail } from '../article/related-articles/related-trail';
import {
  A_READER_TOKEN,
  aLinkCard,
  anEntry,
  aStory,
  aStoryArticle,
  aStoryCard,
} from '../../../testing/entry-testing';
import { labelTallies } from '../../../testing/label-testing';
import { aReaderArticle, aReaderFailure } from '../../../testing/reader-content-testing';
import { INCLUDED_EVERYWHERE } from '../tag-inclusion';
import { OfflineSync } from '../../offline/sync/offline-sync.service';
import { provideTrendingCountStub } from '../../../testing/trending-count-testing';
import {
  FeatureCountStubs,
  provideFeatureCountStubs,
  stubFeatureCounts,
} from '../../../testing/feature-count-testing';

describe('ReaderShellComponent', () => {
  let screen: {
    isNarrow: WritableSignal<boolean>;
    isWide: WritableSignal<boolean>;
    isCoarse: WritableSignal<boolean>;
    isPhone: WritableSignal<boolean>;
  };
  let ctrl: HttpTestingController;
  const qp = new BehaviorSubject(convertToParamMap({}));
  // The reader shell owns the saved-search paths too, so it reads paramMap
  // alongside queryParamMap; a test drives a single saved search through `pp`.
  const pp = new BehaviorSubject(convertToParamMap({}));
  // passkeyOfferAnswered defaults to true so the #624 passkey-offer suite is
  // the only place a boot sees the flag unanswered; isPasskeySupported() is
  // false by default in jsdom regardless (stubbed in only in that describe block).
  const auth = {
    user: signal({
      id: 1,
      email: 'a@b.c',
      catalog: { hasEntries: false },
      mail: { enabled: false },
      preferences: { passkeyOfferAnswered: true },
    }),
    accountLoadFailed: signal(false),
    accountResolved: signal(true),
    loadMe: () => of({}),
    logout: jest.fn(),
    isAdmin: jest.fn().mockReturnValue(false),
    answerPasskeyOffer: jest.fn(() => of(undefined)),
    markPasskeyOfferAnswered: jest.fn(),
  };

  const NO_UNREAD_TOTALS_DTO: UnreadTotalsDto = {
    allItems: 0,
    tags: [],
    networks: [],
    groups: { tags: 0, feeds: 0 },
  };

  const markedReadCountsBody = {
    subscriptions: [{ id: 5, unreadCount: 0, entryCount: 0 }],
    favoritesCount: 0,
    keptCount: 0,
    viewedCount: 0,
    unreadTotals: NO_UNREAD_TOTALS_DTO,
  };

  const subscriptionsBody = {
    subscriptions: [
      {
        id: 5,
        feedId: 55,
        title: 'heise',
        customTitle: null,
        lastFetchedAt: '2026-07-22T10:00:00Z',
        feedUrl: 'https://f/5',
        siteUrl: null,
        status: 'active',
        sourceFormat: 'xml',
        createdAt: 'x',
        tags: [],
        unreadCount: 2,
        entryCount: 9,
        includeInAllItems: true,
        includeInForYou: true,
        includeInYourStream: true,
        includeInSavedSearches: true,
        includeInTrending: true,
        language: null,
        languageEditable: true,
      },
    ],
    socialAccounts: [],
    unreadTotals: { ...NO_UNREAD_TOTALS_DTO, allItems: 2 },
  };
  const entry = anEntry({
    title: 'e1',
    summary: 's',
    excerpt: 's',
    publishedAt: '2026-07-22T11:00:00Z',
  });

  let featureCounts: FeatureCountStubs;

  // A jest.fn() double, not the real HTTP-backed service: this suite asserts
  // the shell CALLS seed correctly, not the store's own caching —
  // that belongs to entry-body.service.spec.ts.
  let bodyStore: {
    seed: jest.Mock;
    body: jest.Mock;
    retry: jest.Mock;
  };

  beforeEach(() => {
    bodyStore = {
      seed: jest.fn(),
      body: jest.fn(() =>
        signal({
          status: 'ok',
          html: null,
          chapters: [],
          transcript: null,
          summary: null,
          articleSite: null,
        }),
      ),
      retry: jest.fn(),
    };
    featureCounts = stubFeatureCounts();
    sessionStorage.clear(); // OnboardingSkip persists here; don't leak across tests
    localStorage.clear(); // LanguageService caches the lang; a de test must not leak into the next
    localStorage.setItem('sfr.jwt', 'signed.in.token');
    auth.isAdmin.mockReturnValue(false); // default non-admin; a test opting in overrides it
    // Reset the #624 offer state too: a test below sets passkeyOfferAnswered
    // to false and calls the two marking methods, and neither must leak into
    // an unrelated test later in this file.
    auth.user.set({
      id: 1,
      email: 'a@b.c',
      catalog: { hasEntries: false },
      mail: { enabled: false },
      preferences: { passkeyOfferAnswered: true },
    });
    auth.accountLoadFailed.set(false);
    auth.answerPasskeyOffer.mockClear();
    auth.markPasskeyOfferAnswered.mockClear();
    qp.next(convertToParamMap({}));
    pp.next(convertToParamMap({}));
    // Provided rather than left to the real service: jsdom's matchMedia answers
    // "no" to every query, so the real one is stuck on wide and a phone-only test
    // has no way to say so. The defaults below match jsdom's all-false answers.
    screen = {
      isNarrow: signal(false),
      isWide: signal(false),
      isCoarse: signal(false),
      isPhone: signal(false),
    };
    configureShell([{ provide: AuthService, useValue: auth }]);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(restorePageScroll);

  function configureShell(
    authProviders: Provider[],
    bodies: Provider = { provide: EntryBodyService, useValue: bodyStore },
  ) {
    TestBed.configureTestingModule({
      imports: [ReaderShellComponent, provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        provideTrendingCountStub(),
        provideFeatureCountStubs(featureCounts),
        {
          provide: ActivatedRoute,
          useValue: { queryParamMap: qp.asObservable(), paramMap: pp.asObservable() },
        },
        ...authProviders,
        { provide: LayoutService, useValue: screen },
        bodies,
        { provide: OfflineSync, useValue: { start: () => undefined } },
        // Defaults to "available", matching every test in this file written before
        // #624 follow-up's instance-wide toggle existed. The "first-login passkey
        // offer" describe block below overrides this per test to cover false/null.
        {
          provide: SetupService,
          useValue: { ensureLoaded: () => of(true), passkeySignInAvailable: signal(true) },
        },
      ],
    });
  }

  /** A fresh module: the outer `beforeEach` already injected `HttpTestingController`,
   *  which Angular refuses to override past. */
  function reconfigureShell(authProviders: Provider[], bodies?: Provider): void {
    TestBed.resetTestingModule();
    configureShell(authProviders, bodies);
    ctrl = TestBed.inject(HttpTestingController);
  }

  const routeStateOf = (fixture: ComponentFixture<ReaderShellComponent>): ReaderRouteState =>
    fixture.debugElement.injector.get(ReaderRouteState);

  /** Answers every state call on the wire with the state `entries` carry (#2779). */
  function answerStates(...entries: EntryDto[]): void {
    ctrl
      .match('https://api.test/api/entries/state')
      .forEach((request) => request.flush({ states: entries.map(pickEntryState) }));
  }

  /** Answers the related-story requests on the wire with an empty page, and returns how many there were (#2919). */
  function answerRelatedArticles(memberCount = 0): number {
    const related = ctrl.match((request) => request.url.endsWith('/story-related'));
    related.forEach((request) => request.flush({ entries: [], nextCursor: null, memberCount }));
    return related.length;
  }

  /** The followed stories load only while Trending is on (#2913). */
  function answerFollowedStories(expected: number): void {
    const followed = ctrl.match('https://api.test/api/trending/followed');
    expect(followed).toHaveLength(expected);
    followed.forEach((request) => request.flush({ stories: [] }));
  }

  const overlays = (fixture: ComponentFixture<ReaderShellComponent>) => [
    ...(fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>(
      '.article-overlay:not(.article-leave)',
    ),
  ];

  function openWide(fixture: ReturnType<typeof boot>): void {
    screen.isWide.set(true);
    fixture.componentInstance.layout.set('pane');
    fixture.detectChanges();
  }

  function openLink(fixture: ReturnType<typeof boot>, params: Record<string, string>): void {
    qp.next(convertToParamMap(params));
    fixture.detectChanges();
    ctrl.match(() => true);
    fixture.detectChanges();
  }

  function boot(entryOverride: Partial<typeof entry> = {}) {
    const fixture = TestBed.createComponent(ReaderShellComponent);
    fixture.detectChanges(); // ngOnInit + initial effects
    const subscriptions = ctrl.match('https://api.test/api/subscriptions');
    expect(subscriptions.length).toBeLessThanOrEqual(1);
    subscriptions.forEach((request) => request.flush(subscriptionsBody));
    ctrl.expectOne('https://api.test/api/tags').flush({ tags: [] });
    ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
    answerFollowedStories(TestBed.inject(PreferencesService).trendingEnabled() ? 1 : 0);
    ctrl.expectOne('https://api.test/api/labels').flush(labelTallies());
    ctrl
      .expectOne('https://api.test/api/for-you/excluded-networks')
      .flush({ excludedNetworks: [] });
    ctrl
      .expectOne('https://api.test/api/all-items/excluded-networks')
      .flush({ excludedNetworks: [] });
    ctrl
      .expectOne('https://api.test/api/your-stream/excluded-networks')
      .flush({ excludedNetworks: [] });
    ctrl
      .expectOne('https://api.test/api/trending/excluded-networks')
      .flush({ excludedNetworks: [] });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [{ ...entry, ...entryOverride }], nextCursor: null });
    answerStates({ ...entry, ...entryOverride });
    // resume() fires on init to pick up a run left in flight by an earlier
    // session; 'none' means there is nothing to resume.
    ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
      status: 'none',
      batchesTotal: null,
      batchesDone: 0,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
    // The sidebar's update badge: the shell checks once on load. No release to
    // report here, so no badge — the request just has to be drained.
    ctrl.expectOne('https://api.test/api/version').flush({
      version: 'dev',
      commit: 'local',
      builtAt: '',
      latest: null,
      updateAvailable: false,
    });
    fixture.detectChanges();
    return fixture;
  }

  describe('Trending switched off on the account (#2017, D39)', () => {
    const trendingRequests = () =>
      ctrl.match((request) => request.url === 'https://api.test/api/trending');
    let navigate: jest.SpyInstance;
    const leftTrending = () =>
      navigate.mock.calls.filter(
        ([, extras]) =>
          extras?.queryParams?.['view'] === null &&
          extras.queryParamsHandling === 'merge' &&
          extras.replaceUrl === true,
      );

    beforeEach(() => {
      TestBed.inject(PreferencesService).setTrendingEnabled(false);
      navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      qp.next(convertToParamMap({ view: 'trending' }));
    });

    it('opens All items for a Trending link, and takes Trending out of the URL', () => {
      const fixture = boot();

      expect(trendingRequests()).toHaveLength(0);
      expect(fixture.componentInstance.selection().kind).toBe('all');
      expect(leftTrending()).toHaveLength(1);
    });

    it('moves an open Trending list to All items when the switch goes off', () => {
      const fixture = boot();
      navigate.mockClear();
      TestBed.inject(PreferencesService).setTrendingEnabled(true);
      fixture.detectChanges();
      trendingRequests().forEach((request) =>
        request.flush({ window: 'day', builtAt: null, stories: [] }),
      );
      expect(fixture.componentInstance.selection().kind).toBe('trending');
      expect(leftTrending()).toHaveLength(0);

      TestBed.inject(PreferencesService).setTrendingEnabled(false);
      fixture.detectChanges();

      expect(fixture.componentInstance.selection().kind).toBe('all');
      expect(leftTrending()).toHaveLength(1);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
    });
  });

  it("keeps a Trending link in the URL while only this device's stale cache says Trending is off (#2017)", () => {
    const claims = btoa(JSON.stringify({ userId: 7 })).replace(/=+$/, '');
    localStorage.setItem('sfr.user.7.trending-enabled', 'false');
    TestBed.inject(TokenStore).set(`header.${claims}.signature`);
    const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    const leftTrending = () =>
      navigate.mock.calls.filter(([, extras]) => extras?.queryParams?.['view'] === null);
    qp.next(convertToParamMap({ view: 'trending' }));
    const fixture = boot();
    expect(fixture.componentInstance.selection().kind).toBe('all');

    const preferences = TestBed.inject(PreferencesService);
    preferences.adopt({
      ...auth.user(),
      preferences: { scrapeFallbackEnabled: false, trendingEnabled: true },
    } as unknown as CurrentUser);
    fixture.detectChanges();

    expect(leftTrending()).toHaveLength(0);
    expect(fixture.componentInstance.selection().kind).toBe('trending');
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/trending')
      .flush({ window: 'day', builtAt: null, stories: [] });
  });

  describe('the Trending window in the URL (#2017, D40)', () => {
    let navigate: jest.SpyInstance;
    const openTrending = (params: Record<string, string>) => {
      TestBed.inject(PreferencesService).setTrendingEnabled(false);
      navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      qp.next(convertToParamMap({ view: 'trending', ...params }));
      const fixture = boot();
      navigate.mockClear();
      TestBed.inject(PreferencesService).setTrendingEnabled(true);
      fixture.detectChanges();
      const request = ctrl.expectOne((each) => each.url === 'https://api.test/api/trending');
      return { fixture, request };
    };
    const windowsWritten = () =>
      navigate.mock.calls
        .filter(([, extras]) => extras?.replaceUrl === true)
        .map(([, extras]) => extras.queryParams);
    const story = () =>
      aStory({
        outletCount: 3,
        viewed: false,
        shareCount: 0,
        articles: [aStoryArticle({ ...entry, id: 77 })],
      });
    const hideButtons = (fixture: { nativeElement: HTMLElement }) =>
      fixture.nativeElement.querySelectorAll('button[aria-label="Hide story"]');

    it('opens the window a deep link names, remembers it, and leaves the URL alone', () => {
      const { request } = openTrending({ window: 'week' });

      expect(request.request.params.get('window')).toBe('week');
      expect(TestBed.inject(TrendingWindowService).window()).toBe('week');
      expect(windowsWritten()).toEqual([]);
      request.flush({ window: 'week', builtAt: null, stories: [] });
    });

    it('lets a named day win over a stored week, and remembers the day', () => {
      TestBed.inject(TrendingWindowService).set('week');
      const { request } = openTrending({ window: 'day' });

      expect(request.request.params.get('window')).toBe('day');
      expect(TestBed.inject(TrendingWindowService).window()).toBe('day');
      request.flush({ window: 'day', builtAt: null, stories: [] });
    });

    it('opens the stored week for a bare link, names it in the URL, and keeps it stored', () => {
      TestBed.inject(TrendingWindowService).set('week');
      const { request } = openTrending({});

      expect(request.request.params.get('window')).toBe('week');
      expect(windowsWritten()).toEqual([{ window: 'week' }]);
      expect(TestBed.inject(TrendingWindowService).window()).toBe('week');
      request.flush({ window: 'week', builtAt: null, stories: [] });
    });

    it("ends every Trending card's action row in Hide", () => {
      const { fixture, request } = openTrending({ window: 'day' });
      request.flush({ window: 'day', builtAt: null, stories: [story()] });
      fixture.detectChanges();

      expect(hideButtons(fixture)).toHaveLength(1);
    });
  });

  describe('previews still loading (#1502)', () => {
    const status = (element: HTMLElement) => element.querySelector('.previews-status')!;

    it('says so once, in one polite region, while a listed post is still being completed', () => {
      const element = boot({ titleDerived: true, pending: true }).nativeElement as HTMLElement;

      expect(status(element).getAttribute('role')).toBe('status');
      expect(status(element).textContent!.trim()).toBe('Loading preview…');
      expect(element.querySelectorAll('[role="status"] app-link-card-placeholder')).toHaveLength(0);
    });

    it('stays quiet while nothing is pending', () => {
      const element = boot().nativeElement as HTMLElement;

      expect(status(element).textContent!.trim()).toBe('');
    });
  });

  // One subscription row in the shape the shell reads. Overlay `id`/`lastFetchedAt`
  // per test to describe "fetched" vs "never fetched" feeds.
  const SUBSCRIPTION_FIXTURE = {
    id: 1,
    feedId: 11,
    title: 'The Verge',
    customTitle: null,
    lastFetchedAt: null as string | null,
    feedUrl: 'https://f/1',
    siteUrl: null,
    status: 'active',
    sourceFormat: 'xml',
    createdAt: 'x',
    tags: [],
    unreadCount: 0,
    language: null,
    languageEditable: true,
  };

  // Boot the shell against a CUSTOM subscriptions list, draining the three
  // requests it always fires (subscriptions, tags, entries) so a later
  // expectOne/expectNone on '/api/catalog' or '/api/refresh' is unambiguous.
  function bootWith(subscriptions: unknown[]) {
    const fixture = TestBed.createComponent(ReaderShellComponent);
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions,
      favoritesCount: 0,
      keptCount: 0,
      socialAccounts: [],
      unreadTotals: NO_UNREAD_TOTALS_DTO,
    });
    ctrl.expectOne('https://api.test/api/tags').flush({ tags: [] });
    ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
    ctrl.expectOne('https://api.test/api/trending/followed').flush({ stories: [] });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
      status: 'none',
      batchesTotal: null,
      batchesDone: 0,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
    // The sidebar's update badge: the shell checks once on load. No release to
    // report here, so no badge — the request just has to be drained.
    ctrl.expectOne('https://api.test/api/version').flush({
      version: 'dev',
      commit: 'local',
      builtAt: '',
      latest: null,
      updateAvailable: false,
    });
    fixture.detectChanges();
    return fixture;
  }

  function catalogOffers(hasEntries: boolean): void {
    auth.user.set({ ...auth.user(), catalog: { hasEntries } });
  }

  it('renders header + sidebar and loads the initial list', () => {
    const element = boot().nativeElement as HTMLElement;
    expect(element.querySelector('app-reader-header')).not.toBeNull();
    expect(element.querySelector('app-sidebar')!.textContent).toContain('heise');
    // The shell's default layout is 'magazine'; the single loaded entry renders
    // as some magazine block. Assert the list mounted and rendered a block rather
    // than pinning the exact tier, which is planner-tuning-dependent.
    expect(element.querySelector('app-entry-list')).not.toBeNull();
    expect(
      element.querySelector(
        'app-entry-hero, app-entry-backdrop, app-entry-wide, app-entry-quote, app-entry-split, ' +
          'app-entry-kicker, app-entry-thumb, app-entry-compact',
      ),
    ).not.toBeNull();
  });

  describe('manual sidebar visibility (wide layout)', () => {
    it('marks the body hidden and offers the show button when the sidebar is hidden', () => {
      const fixture = boot();
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.body')!.classList).not.toContain('sidebar-hidden');
      expect(element.querySelector('.sidebar-show')).toBeNull();

      TestBed.inject(SidebarVisibilityService).hide();
      fixture.detectChanges();

      expect(element.querySelector('.body')!.classList).toContain('sidebar-hidden');
      expect(element.querySelector('.list-header [aria-label="Show sidebar"]')).not.toBeNull();
    });

    it('focuses the show button without scrolling the page when the sidebar hides', () => {
      const fixture = boot();
      const focus = jest.spyOn(HTMLButtonElement.prototype, 'focus');

      TestBed.inject(SidebarVisibilityService).hide();
      fixture.detectChanges();

      const { contexts, calls } = focus.mock;
      focus.mockRestore();
      const show = (fixture.nativeElement as HTMLElement).querySelector(
        '[aria-label="Show sidebar"]',
      );
      expect(calls[contexts.indexOf(show)]).toEqual([{ preventScroll: true }]);
    });

    it('shows the sidebar again when the show button is clicked', () => {
      const fixture = boot();
      const element = fixture.nativeElement as HTMLElement;
      TestBed.inject(SidebarVisibilityService).hide();
      fixture.detectChanges();

      (element.querySelector('[aria-label="Show sidebar"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(TestBed.inject(SidebarVisibilityService).hidden()).toBe(false);
      expect(element.querySelector('.body')!.classList).not.toContain('sidebar-hidden');
    });

    describe('the list corner circle (#1943)', () => {
      function scrollListDown(fixture: ComponentFixture<ReaderShellComponent>): void {
        const list = fixture.debugElement.query(By.directive(EntryListComponent))
          .componentInstance as EntryListComponent;
        list.scrolling.onScroll(900);
        fixture.detectChanges();
      }

      const cornerButton = (fixture: ComponentFixture<ReaderShellComponent>) =>
        (fixture.nativeElement as HTMLElement).querySelector(
          '.end-corner .corner-sidebar',
        ) as HTMLButtonElement | null;

      it('opens the drawer on a narrow layout', () => {
        screen.isNarrow.set(true);
        const fixture = boot();
        scrollListDown(fixture);

        cornerButton(fixture)!.click();
        fixture.detectChanges();

        expect(fixture.componentInstance.sidebarOpen()).toBe(true);
      });

      it('shows a hidden sidebar again on a wide layout', () => {
        const fixture = boot();
        TestBed.inject(SidebarVisibilityService).hide();
        fixture.detectChanges();
        scrollListDown(fixture);

        cornerButton(fixture)!.click();
        fixture.detectChanges();

        expect(TestBed.inject(SidebarVisibilityService).hidden()).toBe(false);
      });

      it('shows before any scroll (#1945)', () => {
        screen.isNarrow.set(true);

        expect(cornerButton(boot())).not.toBeNull();
      });

      it('is absent on a wide layout while the sidebar shows', () => {
        const fixture = boot();
        scrollListDown(fixture);

        expect(
          (fixture.nativeElement as HTMLElement).querySelector('app-to-top-button'),
        ).not.toBeNull();
        expect(cornerButton(fixture)).toBeNull();
      });
    });

    it('never hides the body column on a narrow layout, where the drawer rules', () => {
      screen.isNarrow.set(true);
      const fixture = boot();
      const element = fixture.nativeElement as HTMLElement;
      TestBed.inject(SidebarVisibilityService).hide();
      fixture.detectChanges();

      expect(element.querySelector('.body')!.classList).not.toContain('sidebar-hidden');
      expect(element.querySelector('.sidebar-show')).toBeNull();
    });
  });

  it('claims the page while mounted (#2038)', () => {
    const fixture = boot();
    expect(document.documentElement.classList).toContain('reader-page');
    fixture.destroy();
    expect(document.documentElement.classList).not.toContain('reader-page');
  });

  // #87: the header is an overlay, so hiding it must change the header and
  // nothing else — no layout pass that resizes the scroller under the finger.
  describe('hide-on-scroll header', () => {
    it('publishes a bar height that does not move when the bar does', () => {
      const fixture = boot();
      const element = fixture.nativeElement as HTMLElement;
      // jsdom has no ResizeObserver, so nothing measures the header; stand in
      // for the measurement to exercise everything that depends on it.
      fixture.componentInstance.headerHeight.set(90);
      fixture.detectChanges();
      expect(element.style.getPropertyValue('--app-bar-h')).toBe('90px');
      expect(element.style.getPropertyValue('--app-bar-shift')).toBe('0px');

      // Retract the bar the only way there is now: scroll the list down on the
      // narrow layout, which collapses the list and the app bar mirrors it.
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      // The reservation is unchanged — only the shift moves. That is the fix:
      // the panes' geometry cannot depend on whether the bar is showing.
      expect(element.style.getPropertyValue('--app-bar-h')).toBe('90px');
      expect(element.style.getPropertyValue('--app-bar-shift')).toBe('-90px');
      expect(element.querySelector('app-reader-header')!.classList).toContain('hidden');
      // The old mechanism, and the whole bug: no margin may be involved.
      expect(element.querySelector<HTMLElement>('app-reader-header')!.style.marginTop).toBe('');
    });

    it('shows the header again when the mobile drawer opens', () => {
      // An open drawer holds the bar shown, whatever the list's scroll.
      const fixture = boot();
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);
      expect(fixture.componentInstance.sidebarOpen()).toBe(true);
    });

    it('keeps the header shown when momentum scroll fires after the drawer opens', () => {
      // #121: the open-swipe's touchend shows the header, but inertial scrolling
      // keeps firing scroll events afterwards. One arriving under the open drawer
      // must not re-hide the header — the drawer would then hang below a gap.
      const fixture = boot();
      // Only a narrow layout hides the header at all; force it so the residual
      // scroll would otherwise register as a hide.
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      fixture.componentInstance.headerHeight.set(90);
      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);

      // A residual downward scroll (100 → 500) on the list while the drawer is
      // open. It collapses the list, but the open overlay force-shows the bar.
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();

      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });

    it('re-minimizes the header when the drawer closes over a scrolled-down list', () => {
      // #121 follow-up: opening forces the header back (so the drawer never hangs
      // below a retracted bar), but closing must not leave it expanded over
      // scrolled-down content — that strip overlays the list but isn't its scroller.
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;

      // Swipe up / scroll down: the header minimizes.
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false); // shown while open

      fixture.componentInstance.setSidebarOpen(false);
      fixture.detectChanges();
      // Back to the resting state the scroll offset implies — minimized.
      expect(fixture.componentInstance.headerHidden()).toBe(true);
    });

    it('stays shown while the header reports its own search bar open, even across a scroll', () => {
      // The bar holds the live term and, on a phone, the keyboard — sliding it
      // away under a scroll would hide the text the results depend on.
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      // The trigger that opens the search bar only ever renders on a narrow
      // layout (#408): patch isNarrow alongside isWide so the header's own
      // "close on layout growth" effect doesn't immediately undo the line below.
      (fixture.componentInstance.screen as unknown as { isNarrow: () => boolean }).isNarrow = () =>
        true;
      const header = fixture.debugElement.query(By.directive(ReaderHeaderComponent))
        .componentInstance as ReaderHeaderComponent;

      header.openSearch();
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);

      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();

      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });

    it('returns to the resting state for the current offset once the search bar closes', () => {
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      (fixture.componentInstance.screen as unknown as { isNarrow: () => boolean }).isNarrow = () =>
        true;
      const header = fixture.debugElement.query(By.directive(ReaderHeaderComponent))
        .componentInstance as ReaderHeaderComponent;

      // Scroll down first so the resting state the bar returns to is minimized,
      // not just whatever the header happened to hold before opening.
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      header.openSearch();
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);

      header.closeSearch();
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);
    });

    it('stays shown when the search bar closes while the drawer is still open', () => {
      // Both overlays open, then only search closes: the drawer alone is still
      // reason enough to keep the header shown. Two independent force-show/resolve
      // writers (one per overlay) would overwrite each other's resting-state resolution.
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      (fixture.componentInstance.screen as unknown as { isNarrow: () => boolean }).isNarrow = () =>
        true;
      const header = fixture.debugElement.query(By.directive(ReaderHeaderComponent))
        .componentInstance as ReaderHeaderComponent;

      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      fixture.componentInstance.setSidebarOpen(true);
      header.openSearch();
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);

      header.closeSearch();
      fixture.detectChanges();
      // The drawer is still open — the header must not retract under it.
      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });

    it('stays shown when the drawer closes while the search bar is still open', () => {
      // The reverse order: search opens first, then the drawer opens and
      // closes (e.g. the edge-swipe gesture). The search bar alone is still
      // reason enough to keep the header shown.
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      (fixture.componentInstance.screen as unknown as { isNarrow: () => boolean }).isNarrow = () =>
        true;
      const header = fixture.debugElement.query(By.directive(ReaderHeaderComponent))
        .componentInstance as ReaderHeaderComponent;

      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      header.openSearch();
      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);

      fixture.componentInstance.setSidebarOpen(false);
      fixture.detectChanges();
      // The search bar is still open — the header must not retract under it.
      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });

    it('shows the bar again when a new list is chosen while scrolled down (#630)', async () => {
      // The drawer auto-closes while the OUTGOING list is still rendered and
      // scrolled down (#254); the bar must not take its state from that offset.
      const fixture = boot();
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(500);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      // Open the drawer (bar shows), then pick a saved search from it. The
      // navigation auto-closes the drawer; the outgoing list is still at
      // 500 at that instant.
      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      qp.next(convertToParamMap({ q: 'news' }));
      await TestBed.inject(Router).navigateByUrl('/?q=news');
      fixture.detectChanges();
      expect(fixture.componentInstance.sidebarOpen()).toBe(false);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });
  });

  /** Drive the entry list's real scroller, the page (#2038): set the document's offset
   *  and fire the window scroll its PageScrollHost hears. */
  function listScroller() {
    const page = trackPageScrollTop();
    return {
      get top(): number {
        return page.top;
      },
      scrollTo(top: number): void {
        page.top = top;
        window.dispatchEvent(new Event('scroll'));
      },
    };
  }

  describe('returning from a full-screen article (#128)', () => {
    /** An extra scroller under the shell (the article overlay's, say), with its
     *  own coordinate space, heard by the same capture-phase listener. */
    function scroller(fixture: ReturnType<typeof boot>) {
      const element = document.createElement('div');
      let top = 0;
      Object.defineProperty(element, 'scrollTop', { get: () => top, configurable: true });
      (fixture.nativeElement as HTMLElement).appendChild(element);
      return {
        el: element,
        scrollTo(next: number): void {
          top = next;
          element.dispatchEvent(new Event('scroll'));
        },
      };
    }

    function bootNarrowScrolledDown() {
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      const rows = listScroller();
      rows.scrollTo(100);
      rows.scrollTo(800);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);
      return { fixture, rows };
    }

    function openArticle(fixture: ReturnType<typeof boot>): void {
      qp.next(convertToParamMap({ entry: '1' }));
      fixture.detectChanges();
      ctrl.expectOne('https://api.test/api/entries/1/state').flush({
        state: {
          entryId: 1,
          isHidden: true,
          isFavorite: false,
          isKept: false,
          hiddenAt: 'x',
          isViewed: true,
          viewedAt: 'x',
        },
      });
      fixture.detectChanges();
      expect(fixture.componentInstance.articleFullscreen()).toBe(true);
    }

    function closeArticle(fixture: ReturnType<typeof boot>): void {
      qp.next(convertToParamMap({ entry: null }));
      fixture.detectChanges();
      expect(fixture.componentInstance.articleFullscreen()).toBe(false);
    }

    it('leaves the list bar alone across article open and close', () => {
      // The full-screen article is a layer above the whole list, bar included,
      // with its own toolbar. Opening and closing it must not touch the bar's
      // hide-on-scroll state — the list is revealed exactly as it was left (#128).
      const { fixture } = bootNarrowScrolledDown();
      openArticle(fixture);
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      closeArticle(fixture);
      expect(fixture.componentInstance.headerHidden()).toBe(true);
    });

    it('hears no scroller but the list', () => {
      // #128: only the entry list's typed scrolled output drives the bar, never
      // the article overlay's scroller or the tag row's re-snap.
      const { fixture, rows } = bootNarrowScrolledDown();
      openArticle(fixture);

      const article = scroller(fixture);
      article.scrollTo(100);
      article.scrollTo(2000);
      const tagRowLike = scroller(fixture);
      tagRowLike.scrollTo(0); // horizontal snap: scrollTop stays 0
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      closeArticle(fixture);
      window.dispatchEvent(new Event('touchstart'));
      rows.scrollTo(810); // a small further scroll DOWN on the list
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(true);

      rows.scrollTo(300); // a real scroll UP still expands the header
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });

    it('restores the drawer-close header state from the list, not the article', () => {
      // setSidebarOpen(false) re-derives the header from "the" scroll offset.
      // After deep-scrolling an article, that offset must be the list's own —
      // here near the top, so the header must stay expanded.
      const fixture = boot();
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        false;
      const rows = listScroller();
      rows.scrollTo(30);
      rows.scrollTo(10);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);

      openArticle(fixture);
      const article = scroller(fixture);
      article.scrollTo(100);
      article.scrollTo(2000);
      fixture.detectChanges();
      closeArticle(fixture);

      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      fixture.componentInstance.setSidebarOpen(false);
      fixture.detectChanges();
      expect(fixture.componentInstance.headerHidden()).toBe(false);
    });

    afterEach(() => {
      jest.restoreAllMocks();
    });

    it('pins the list where it stood and opens the article at its lead (#2038, #2088)', () => {
      screen.isCoarse.set(true);
      const { fixture, rows } = bootNarrowScrolledDown();
      const list = (fixture.nativeElement as HTMLElement).querySelector('section.list')!;

      openArticle(fixture);
      expect(list.classList).toContain('page-covered');
      expect(rows.top).toBe(PAGE_LEAD_REM * 16);

      closeArticle(fixture);
      expect(list.classList).not.toContain('page-covered');
      expect(rows.top).toBe(800);
    });

    it('leaves the list bar alone while the article scrolls the page (#2038)', () => {
      const { fixture, rows } = bootNarrowScrolledDown();
      openArticle(fixture);

      rows.scrollTo(100);
      rows.scrollTo(30); // a scroll UP would expand a list that heard it
      fixture.detectChanges();

      expect(fixture.componentInstance.headerHidden()).toBe(true);
    });

    it('hands the next route a page at the top when the reader goes with an article open (#2038)', () => {
      const { fixture, rows } = bootNarrowScrolledDown();
      openArticle(fixture);
      rows.scrollTo(500);

      fixture.destroy();

      expect(rows.top).toBe(0);
      expect(document.documentElement.classList).not.toContain('page-overlaid');
    });

    it('holds the page for the drawer only, never with a CDK block (#2038, #2088)', () => {
      const root = document.documentElement;
      stubPageHeight(5000);
      jest.spyOn(window, 'scroll').mockImplementation(() => undefined);
      const { fixture } = bootNarrowScrolledDown();
      screen.isNarrow.set(true);

      openArticle(fixture);
      expect(root.classList).not.toContain('page-held');
      closeArticle(fixture);

      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();
      expect(root.classList).toContain('page-held');
      expect(root.classList).not.toContain('cdk-global-scrollblock');
    });
  });

  it('marks the opened entry read and viewed', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
    expect(testRequest.request.body).toEqual({ isViewed: true });
    testRequest.flush({
      state: {
        entryId: 1,
        isHidden: true,
        isFavorite: false,
        isKept: false,
        hiddenAt: 'x',
        isViewed: true,
        viewedAt: 'x',
      },
    });
    expect(fixture.nativeElement.querySelector('app-reader-view')).not.toBeNull();
  });

  it('drops the saved-search unread count when an unread matching entry is opened (#645)', () => {
    const fixture = boot();
    const store = fixture.componentInstance.savedSearchesStore;
    store.load();
    ctrl.expectOne('https://api.test/api/saved-searches').flush({
      savedSearches: [
        {
          id: 7,
          term: 'news',
          wholeWord: false,
          phrase: false,
          position: 0,
          unreadEntryIds: [1, 2],
        },
      ],
    });
    expect(store.savedSearches()[0].unreadCount).toBe(2);

    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();

    // Opening reads entry 1 optimistically, so the badge drops at once — before
    // the state PATCH even resolves, no reload of the saved searches.
    expect(store.savedSearches()[0].unreadCount).toBe(1);
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({
      state: {
        entryId: 1,
        isHidden: true,
        isFavorite: false,
        isKept: false,
        hiddenAt: 'x',
        isViewed: true,
        viewedAt: 'x',
      },
    });
    ctrl.expectNone('https://api.test/api/saved-searches');
  });

  it('restores the saved-search unread count when the open PATCH fails (#645)', () => {
    const fixture = boot();
    const store = fixture.componentInstance.savedSearchesStore;
    store.load();
    ctrl.expectOne('https://api.test/api/saved-searches').flush({
      savedSearches: [
        {
          id: 7,
          term: 'news',
          wholeWord: false,
          phrase: false,
          position: 0,
          unreadEntryIds: [1, 2],
        },
      ],
    });

    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    expect(store.savedSearches()[0].unreadCount).toBe(1);

    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    fixture.detectChanges();

    // The read rolled back, so the entry is unread again and the badge returns.
    expect(store.savedSearches()[0].unreadCount).toBe(2);
  });

  it('marks the opened entry read and viewed only once even when the PATCH fails', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
    expect(testRequest.request.body).toEqual({ isViewed: true });
    testRequest.flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    fixture.detectChanges();
    // The entry is still unread/unviewed (rollback), but the effect must NOT
    // re-fire a PATCH.
    ctrl.expectNone((request) => request.url.endsWith('/entries/1/state'));
    expect(answerRelatedArticles()).toBe(1);
    ctrl.verify();
  });

  it('marks an already-read entry viewed on open', () => {
    const fixture = boot({ isHidden: true });
    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
    expect(testRequest.request.body).toEqual({ isViewed: true });
    testRequest.flush({
      state: {
        entryId: 1,
        isHidden: true,
        isFavorite: false,
        isKept: false,
        hiddenAt: 'x',
        isViewed: true,
        viewedAt: 'x',
      },
    });
  });

  it('does not re-mark an already-viewed entry on open', () => {
    const fixture = boot({ isHidden: true, isViewed: true });
    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    ctrl.expectNone((request) => request.url.endsWith('/entries/1/state'));
    expect(answerRelatedArticles()).toBe(1);
    ctrl.verify();
  });

  describe('the layers of a related chain (#2969)', () => {
    const LINK = `${A_READER_TOKEN}~https://news.test/story`;
    type Shell = ComponentFixture<ReaderShellComponent>;

    const trailOf = (fixture: Shell) => fixture.debugElement.injector.get(RelatedTrail);
    const list = (fixture: Shell) =>
      (fixture.nativeElement as HTMLElement).querySelector('section.list')!;
    const readerIn = (overlay: HTMLElement) => overlay.querySelector('app-reader-view');
    const titleIn = (overlay: HTMLElement) =>
      overlay.querySelector('h1.title')?.textContent?.trim();
    const relatedToggleIn = (overlay: HTMLElement) =>
      overlay.querySelector<HTMLButtonElement>('.related-toggle')!;
    const covered = (fixture: Shell) =>
      overlays(fixture).map((overlay) => overlay.classList.contains('page-covered'));

    const article = (id: number) => ({
      ...entry,
      id,
      title: `e${id}`,
      isHidden: true,
      isViewed: true,
    });

    function routeTo(fixture: Shell, params: Record<string, string>): void {
      qp.next(convertToParamMap(params));
      fixture.detectChanges();
    }

    /** Renders the shell's own view alone, with the trail's effect on the new route still to run. */
    function renderBeforeEffects(fixture: Shell): void {
      fixture.debugElement.injector.get(ChangeDetectorRef).detectChanges();
    }

    function answerLinkPage(): void {
      ctrl
        .match((request) => request.url.includes('/reader'))
        .forEach((request) =>
          request.flush(
            aReaderArticle({
              url: 'https://news.test/story',
              title: 'The linked story',
              siteName: 'News',
              contentHtml: '<p>Linked.</p>',
            }),
          ),
        );
    }

    function answerEntry(fixture: Shell, id: number, overrides: Partial<EntryDto> = {}): void {
      ctrl.expectOne(`https://api.test/api/entries/${id}`).flush({
        entry: { ...article(id), ...overrides, contentHtml: `<p>${id}</p>` },
        completed: { id },
      });
      fixture.detectChanges();
      answerStates(article(id));
      answerRelatedArticles(3);
      fixture.detectChanges();
    }

    function openFirst(
      params: Record<string, string> = { entry: '1' },
      overrides: Partial<EntryDto> = {},
    ): Shell {
      const fixture = boot({ isHidden: true, isViewed: true, ...overrides });
      routeTo(fixture, params);
      answerLinkPage();
      answerRelatedArticles(3);
      fixture.detectChanges();
      return fixture;
    }

    function startJump(fixture: Shell, params: Record<string, string>): void {
      trailOf(fixture).record();
      routeTo(fixture, params);
    }

    function jumpTo(fixture: Shell, id: number, overrides: Partial<EntryDto> = {}): void {
      startJump(fixture, { entry: `${id}` });
      answerEntry(fixture, id, overrides);
    }

    function pressBackOn(fixture: Shell, overlay: HTMLElement): void {
      fixture.debugElement
        .query((element) => element.nativeElement === overlay)
        .query(By.css('app-reader-view, app-link-reader'))
        .triggerEventHandler('back');
    }

    const navigations = () =>
      jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

    const lastNavigation = (navigate: jest.SpyInstance) => navigate.mock.lastCall[1].queryParams;

    describe('stepping back through related articles (#2919)', () => {
      const topReader = (fixture: Shell) =>
        fixture.debugElement.query(
          By.css(
            '.article-overlay:not(.page-covered) app-reader-view, section.reader app-reader-view',
          ),
        );

      const triggerBack = (fixture: Shell) => topReader(fixture).triggerEventHandler('back');

      it('steps back to the previous article instead of closing', () => {
        const fixture = openFirst();
        jumpTo(fixture, 2);
        const navigate = jest.spyOn(TestBed.inject(Router), 'navigate');
        const closeEntry = jest.spyOn(fixture.componentInstance.entryActions, 'closeEntry');

        triggerBack(fixture);

        expect(closeEntry).not.toHaveBeenCalled();
        expect(navigate).toHaveBeenCalledWith(
          [],
          expect.objectContaining({
            queryParams: { entry: '1', link: null },
            queryParamsHandling: 'merge',
          }),
        );
      });

      it('closes to the list on the chain’s first article', () => {
        const fixture = openFirst();
        const closeEntry = jest.spyOn(fixture.componentInstance.entryActions, 'closeEntry');

        triggerBack(fixture);

        expect(closeEntry).toHaveBeenCalled();
      });

      it('lets the show-sidebar button open the sidebar and keeps the trail', () => {
        const fixture = openFirst();
        TestBed.inject(SidebarVisibilityService).hide();
        fixture.detectChanges();
        jumpTo(fixture, 2);

        (
          (fixture.nativeElement as HTMLElement).querySelector(
            '[aria-label="Show sidebar"]',
          ) as HTMLButtonElement
        ).click();
        fixture.detectChanges();

        expect(TestBed.inject(SidebarVisibilityService).hidden()).toBe(false);
        expect(trailOf(fixture).depth()).toBe(1);
      });

      it('names the article back returns to while a chain is open', () => {
        const fixture = openFirst();
        const reader = () => topReader(fixture).componentInstance as ReaderViewComponent;
        expect(reader().returnsTo()).toBe('list');

        jumpTo(fixture, 2);

        expect(reader().returnsTo()).toBe('article');
      });
    });

    it('keeps the left article mounted beneath a related one', () => {
      const fixture = openFirst();
      const left = readerIn(overlays(fixture)[0]);

      jumpTo(fixture, 2);

      expect(left).not.toBeNull();
      expect(overlays(fixture).map(titleIn)).toEqual(['e1', 'e2']);
      expect(covered(fixture)).toEqual([true, false]);
      expect(readerIn(overlays(fixture)[0])).toBe(left);
    });

    it('never shows the next article in the layer of the one left', () => {
      const fixture = openFirst();
      const left = fixture.debugElement.query(By.directive(ReaderViewComponent))
        .componentInstance as ReaderViewComponent;
      TestBed.inject(EntriesStore).holdUnlisted(article(2), () => undefined);

      trailOf(fixture).record();
      qp.next(convertToParamMap({ entry: '2' }));
      renderBeforeEffects(fixture);
      expect(fixture.componentInstance.entryId()).toBe(2);
      expect(trailOf(fixture).depth()).toBe(0);
      expect(left.entry().id).toBe(1);

      fixture.detectChanges();
      expect(left.entry().id).toBe(1);
      expect(overlays(fixture).map(titleIn)).toEqual(['e1', 'e2']);
    });

    it('uncovers that article on back, with nothing fetched', () => {
      const fixture = openFirst();
      relatedToggleIn(overlays(fixture)[0]).click();
      fixture.detectChanges();
      answerRelatedArticles(3);
      fixture.detectChanges();
      const left = readerIn(overlays(fixture)[0]);
      jumpTo(fixture, 2);
      ctrl.match(() => true);
      const navigate = navigations();

      pressBackOn(fixture, overlays(fixture)[1]);
      expect(lastNavigation(navigate)).toEqual({ entry: '1', link: null });
      routeTo(fixture, { entry: '1' });

      expect(overlays(fixture)).toHaveLength(1);
      expect(covered(fixture)).toEqual([false]);
      expect(readerIn(overlays(fixture)[0])).toBe(left);
      expect(relatedToggleIn(overlays(fixture)[0]).getAttribute('aria-expanded')).toBe('true');
      expect(ctrl.match(() => true).map((request) => request.request.url)).toEqual([]);
    });

    it('keeps the articles the browser goes back through', () => {
      const fixture = openFirst();
      jumpTo(fixture, 2);
      jumpTo(fixture, 3);
      const [first, second] = overlays(fixture).map(readerIn);

      routeTo(fixture, { entry: '2' });
      expect(overlays(fixture)).toHaveLength(2);
      expect(readerIn(overlays(fixture)[0])).toBe(first);
      expect(readerIn(overlays(fixture)[1])).toBe(second);
      expect(covered(fixture)).toEqual([true, false]);

      routeTo(fixture, { entry: '1' });
      expect(overlays(fixture)).toHaveLength(1);
      expect(readerIn(overlays(fixture)[0])).toBe(first);
    });

    it('leaves no article over a list opened after a card was tapped twice', () => {
      const fixture = openFirst();
      startJump(fixture, { entry: '2' });

      trailOf(fixture).record();
      (TestBed.inject(Router).events as Subject<RouterEvent>).next(
        new NavigationSkipped(2, '/?entry=2', '', NavigationSkippedCode.IgnoredSameUrlNavigation),
      );
      routeTo(fixture, { tag: '5' });

      expect(overlays(fixture)).toEqual([]);
      expect(list(fixture).classList).not.toContain('page-covered');
    });

    it('goes back to the left article when the next one fails, so its card asks again', async () => {
      const fixture = openFirst();
      const left = readerIn(overlays(fixture)[0]);
      const navigate = navigations();
      const showProblem = jest.spyOn(TestBed.inject(ToastService), 'showProblem');
      startJump(fixture, { entry: '2' });

      ctrl
        .expectOne('https://api.test/api/entries/2')
        .flush({ type: 'x', title: 'Broken', status: 500 }, { status: 500, statusText: 'err' });
      await new Promise((resolve) => setTimeout(resolve));
      expect(showProblem).toHaveBeenCalledWith(expect.objectContaining({ title: 'Broken' }));
      expect(lastNavigation(navigate)).toEqual({ entry: '1', link: null });
      routeTo(fixture, { entry: '1' });

      expect(overlays(fixture)).toHaveLength(1);
      expect(readerIn(overlays(fixture)[0])).toBe(left);

      jumpTo(fixture, 2);
      expect(overlays(fixture).map(titleIn)).toEqual(['e1', 'e2']);
    });

    it('stacks a related article over a link reader', () => {
      const fixture = openFirst({ entry: '1', link: LINK });
      const linkReader = overlays(fixture)[1].querySelector('app-link-reader');
      expect(linkReader).not.toBeNull();

      jumpTo(fixture, 2);

      expect(covered(fixture)).toEqual([true, true, false]);
      expect(overlays(fixture)[1].querySelector('app-link-reader')).toBe(linkReader);
      expect(titleIn(overlays(fixture)[2])).toBe('e2');
    });

    it('drops every layer when the chain closes to the list', () => {
      const fixture = openFirst();
      jumpTo(fixture, 2);

      routeTo(fixture, {});

      expect(overlays(fixture)).toEqual([]);
      expect(list(fixture).classList).not.toContain('page-covered');
      expect(fixture.componentInstance.articleFullscreen()).toBe(false);
    });

    it("a link opened in a related article's body keeps both articles mounted", () => {
      const fixture = openFirst();
      jumpTo(fixture, 2);
      const readers = overlays(fixture).map(readerIn);

      routeTo(fixture, { entry: '2', link: LINK });

      expect(covered(fixture)).toEqual([true, true, false]);
      expect(readers[0]).toBe(readerIn(overlays(fixture)[0]));
      expect(readers[1]).toBe(readerIn(overlays(fixture)[1]));
      expect(overlays(fixture)[2].querySelector('app-link-reader')).not.toBeNull();
    });

    it('back from an article whose next one is still loading leaves that article', () => {
      const fixture = openFirst();
      const navigate = navigations();
      const left = readerIn(overlays(fixture)[0]);
      startJump(fixture, { entry: '2' });
      expect(overlays(fixture)).toHaveLength(1);
      expect(readerIn(overlays(fixture)[0])).toBe(left);
      expect(covered(fixture)).toEqual([false]);
      expect(list(fixture).classList).toContain('page-covered');

      pressBackOn(fixture, overlays(fixture)[0]);
      expect(lastNavigation(navigate)).toEqual({ entry: null, link: null });

      answerEntry(fixture, 2);
      startJump(fixture, { entry: '3' });
      expect(covered(fixture)).toEqual([true, false]);

      pressBackOn(fixture, overlays(fixture)[1]);
      expect(lastNavigation(navigate)).toEqual({ entry: '1', link: null });
      routeTo(fixture, { entry: '1' });

      expect(overlays(fixture)).toHaveLength(1);
      expect(readerIn(overlays(fixture)[0])).toBe(left);
      expect(covered(fixture)).toEqual([false]);
    });

    it('leaves the current article on top when the one beneath it loads late', () => {
      const fixture = openFirst();
      startJump(fixture, { entry: '2' });
      jumpTo(fixture, 3);

      answerEntry(fixture, 2);

      expect(overlays(fixture).map(titleIn)).toEqual(['e1', 'e3']);
      expect(covered(fixture)).toEqual([true, false]);
    });

    it('shows a change to a covered article on its layer', () => {
      const fixture = openFirst();
      jumpTo(fixture, 2);
      const left = fixture.debugElement.queryAll(By.directive(ReaderViewComponent))[0]
        .componentInstance as ReaderViewComponent;
      expect(left.entry().isFavorite).toBe(false);

      fixture.componentInstance.entryActions.favorite(left.entry());
      fixture.detectChanges();

      expect(left.entry()).toMatchObject({ id: 1, isFavorite: true });
    });

    describe('an open article the reloaded list no longer holds', () => {
      const keepButtonIn = (overlay: HTMLElement) =>
        overlay.querySelector<HTMLButtonElement>('button[aria-label="Keep"]')!;

      function reloadListWithout(fixture: Shell): void {
        TestBed.inject(EntriesStore).reload();
        ctrl
          .expectOne((request) => request.url === 'https://api.test/api/entries')
          .flush({ entries: [], nextCursor: null });
        fixture.detectChanges();
      }

      it('still takes a Keep, in the view it was read in', () => {
        const fixture = openFirst();
        const reader = readerIn(overlays(fixture)[0]);

        reloadListWithout(fixture);
        answerEntry(fixture, 1);
        keepButtonIn(overlays(fixture)[0]).click();
        fixture.detectChanges();

        const patch = ctrl.expectOne('https://api.test/api/entries/1/state');
        expect(patch.request.body).toEqual({ isKept: true });
        expect(keepButtonIn(overlays(fixture)[0]).getAttribute('aria-pressed')).toBe('true');
        expect(readerIn(overlays(fixture)[0])).toBe(reader);
        expect(routeStateOf(fixture).openEntry()?.id).toBe(1);
      });

      it('stays on screen without a word when it cannot be fetched, and is asked for once', async () => {
        const fixture = openFirst();
        jumpTo(fixture, 2);
        const navigate = navigations();
        const showProblem = jest.spyOn(TestBed.inject(ToastService), 'showProblem');
        routeTo(fixture, { entry: '1' });
        const reader = readerIn(overlays(fixture)[0]);

        reloadListWithout(fixture);
        ctrl
          .expectOne('https://api.test/api/entries/1')
          .flush(null, { status: 500, statusText: 'err' });
        await new Promise((resolve) => setTimeout(resolve));
        fixture.detectChanges();
        reloadListWithout(fixture);

        ctrl.expectNone('https://api.test/api/entries/1');
        expect(showProblem).not.toHaveBeenCalled();
        expect(navigate).not.toHaveBeenCalled();
        expect(readerIn(overlays(fixture)[0])).toBe(reader);
      });

      it('shows no problem over a related article that cannot be fetched again', async () => {
        const fixture = openFirst();
        jumpTo(fixture, 2);
        const navigate = navigations();
        const showProblem = jest.spyOn(TestBed.inject(ToastService), 'showProblem');

        TestBed.inject(EntriesStore).releaseUnlisted();
        fixture.detectChanges();
        ctrl
          .expectOne('https://api.test/api/entries/2')
          .flush(null, { status: 500, statusText: 'err' });
        await new Promise((resolve) => setTimeout(resolve));
        fixture.detectChanges();

        expect(showProblem).not.toHaveBeenCalled();
        expect(navigate).not.toHaveBeenCalled();
        expect(overlays(fixture).map(titleIn)).toEqual(['e1', 'e2']);
      });
    });

    describe('signing out', () => {
      async function signOut(fixture: Shell) {
        const navigate = navigations();
        const showProblem = jest.spyOn(TestBed.inject(ToastService), 'showProblem');
        TestBed.inject(TokenStore).clear();
        fixture.detectChanges();
        const asked = ctrl.match((request) => /\/entries\/\d+$/.test(request.url));
        asked.forEach((request) => request.flush(null, { status: 401, statusText: 'err' }));
        await new Promise((resolve) => setTimeout(resolve));
        fixture.detectChanges();
        return {
          asked: asked.length,
          toasts: showProblem.mock.calls.length,
          navigations: navigate.mock.calls.length,
        };
      }

      it('asks for no article again, and goes nowhere', async () => {
        const fixture = openFirst();
        jumpTo(fixture, 2);

        expect(await signOut(fixture)).toEqual({ asked: 0, toasts: 0, navigations: 0 });
      });

      it('goes nowhere when the next article’s answer is what ended the session', async () => {
        const fixture = openFirst();
        startJump(fixture, { entry: '2' });

        expect(await signOut(fixture)).toEqual({ asked: 1, toasts: 0, navigations: 0 });
      });
    });

    describe('the reader and original views', () => {
      const WITH_PAGE = { url: 'https://news.test/page' };
      const bodyIn = (overlay: HTMLElement) => overlay.querySelector('.content')?.textContent;
      const modeToggleIn = (overlay: HTMLElement) =>
        overlay.querySelector<HTMLButtonElement>('button.mode');

      async function answerReader(fixture: Shell, id: number, content: ReaderContent) {
        await new Promise((resolve) => setTimeout(resolve));
        ctrl.expectOne(`https://api.test/api/entries/${id}/reader`).flush(content);
        fixture.detectChanges();
      }

      const extracted = (text: string) => aReaderArticle({ contentHtml: `<p>${text}</p>` });

      function goBack(fixture: Shell): void {
        navigations();
        pressBackOn(fixture, overlays(fixture)[1]);
        routeTo(fixture, { entry: '1' });
      }

      it('keeps the extracted article when the related one fails to extract', async () => {
        const fixture = openFirst({ entry: '1' }, WITH_PAGE);
        await answerReader(fixture, 1, extracted('First extracted'));
        jumpTo(fixture, 2, WITH_PAGE);
        await answerReader(fixture, 2, aReaderFailure());

        const [first, second] = overlays(fixture);
        expect(bodyIn(first)).toBe('First extracted');
        expect(modeToggleIn(first)).not.toBeNull();
        expect(modeToggleIn(second)).toBeNull();

        goBack(fixture);

        expect(bodyIn(overlays(fixture)[0])).toBe('First extracted');
        expect(modeToggleIn(overlays(fixture)[0])).not.toBeNull();
      });

      it('keeps a failed article on its own body when the related one extracts', async () => {
        const fixture = openFirst({ entry: '1' }, WITH_PAGE);
        await answerReader(fixture, 1, aReaderFailure());
        jumpTo(fixture, 2, WITH_PAGE);
        await answerReader(fixture, 2, extracted('Second extracted'));

        const [first, second] = overlays(fixture);
        expect(bodyIn(second)).toBe('Second extracted');
        expect(modeToggleIn(first)).toBeNull();
        expect(first.querySelector('app-warning-box')).not.toBeNull();

        goBack(fixture);

        expect(modeToggleIn(overlays(fixture)[0])).toBeNull();
        expect(overlays(fixture)[0].querySelector('app-warning-box')).not.toBeNull();
      });

      it('keeps an article switched to its original beneath a related one', async () => {
        const fixture = openFirst({ entry: '1' }, WITH_PAGE);
        await answerReader(fixture, 1, extracted('First extracted'));
        modeToggleIn(overlays(fixture)[0])!.click();
        fixture.detectChanges();
        const original = bodyIn(overlays(fixture)[0]);
        expect(original).not.toBe('First extracted');

        jumpTo(fixture, 2, WITH_PAGE);
        await answerReader(fixture, 2, extracted('Second extracted'));
        expect(bodyIn(overlays(fixture)[0])).toBe(original);

        goBack(fixture);

        expect(bodyIn(overlays(fixture)[0])).toBe(original);
        expect(modeToggleIn(overlays(fixture)[0])!.getAttribute('aria-pressed')).toBe('false');
      });
    });

    it('reopens the related section in the split view when the next article fails', async () => {
      screen.isWide.set(true);
      const fixture = boot({ isHidden: true, isViewed: true });
      fixture.componentInstance.layout.set('pane');
      routeTo(fixture, { entry: '1' });
      answerRelatedArticles(3);
      fixture.detectChanges();
      navigations();
      const pane = (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>('.reader')!;
      expect(relatedToggleIn(pane).getAttribute('aria-expanded')).toBe('false');

      startJump(fixture, { entry: '2' });
      expect(readerIn(pane)).toBeNull();
      ctrl
        .expectOne('https://api.test/api/entries/2')
        .flush(null, { status: 500, statusText: 'err' });
      await new Promise((resolve) => setTimeout(resolve));
      routeTo(fixture, { entry: '1' });
      answerRelatedArticles(3);
      fixture.detectChanges();

      expect(relatedToggleIn(pane).getAttribute('aria-expanded')).toBe('true');
    });

    it('shows the current article alone in the split view', () => {
      screen.isWide.set(true);
      const fixture = boot({ isHidden: true, isViewed: true });
      fixture.componentInstance.layout.set('pane');
      routeTo(fixture, { entry: '1' });
      answerRelatedArticles(3);

      jumpTo(fixture, 2);

      const readers = fixture.debugElement.queryAll(By.directive(ReaderViewComponent));
      expect(readers).toHaveLength(1);
      expect(readers[0].componentInstance.entry().id).toBe(2);
      expect(readers[0].componentInstance.returnsTo()).toBe('article');
      expect(overlays(fixture)).toEqual([]);
      const navigate = navigations();

      readers[0].triggerEventHandler('back');

      expect(lastNavigation(navigate)).toEqual({ entry: '1', link: null });
    });
  });

  it('asks for the For You count again when a single read happens on another list (#1700)', () => {
    const fixture = boot();
    expect(featureCounts.forYou.load).not.toHaveBeenCalled();

    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({
      state: {
        entryId: 1,
        isHidden: true,
        isFavorite: false,
        isKept: false,
        hiddenAt: 'x',
        isViewed: true,
        viewedAt: 'x',
      },
    });
    ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);

    expect(featureCounts.forYou.load).toHaveBeenCalledTimes(1);
    expect(featureCounts.notifications.load).not.toHaveBeenCalled();
  });

  it('does not re-mark the open entry viewed after the user un-ticks it', () => {
    // The tick must turn off and stay off. The auto-open effect (which marks the
    // open entry viewed once) must not re-fire when un-ticking flips isViewed
    // back to false — otherwise it re-marks the entry and the tick never flips.
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({
      state: {
        entryId: 1,
        isHidden: true,
        isFavorite: false,
        isKept: false,
        hiddenAt: 'x',
        isViewed: true,
        viewedAt: 'x',
      },
    });
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/subscriptions/counts');

    fixture.componentInstance.entryActions.toggleRead(routeStateOf(fixture).openEntry()!);
    fixture.detectChanges();

    const patches = ctrl.match((request) => request.url.endsWith('/entries/1/state'));
    expect(patches.map((patch) => patch.request.body)).toEqual([{ isViewed: false }]);
    patches.forEach((patch) =>
      patch.flush({
        state: {
          entryId: 1,
          isHidden: true,
          isFavorite: false,
          isKept: false,
          hiddenAt: 'x',
          isViewed: false,
          viewedAt: null,
        },
      }),
    );
    fixture.detectChanges();
    ctrl.expectNone((request) => request.url.endsWith('/entries/1/state'));
    expect(answerRelatedArticles()).toBe(1);
    ctrl.verify();
  });

  it('marks the entry viewed when the original-article link is followed', () => {
    // Open fires only the viewed patch, which fails and rolls back below, so
    // the link click is the real retry path this test exercises.
    const fixture = boot({ isHidden: true });
    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    fixture.detectChanges();

    fixture.componentInstance.entryActions.openOriginal({
      ...entry,
      isHidden: true,
      isViewed: false,
    });
    const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
    expect(testRequest.request.body).toEqual({ isViewed: true });
  });

  // Direct invocation above proves openOriginal's own logic, but not that the
  // template wires the click to it — there are TWO <app-reader-view> sites (wide
  // pane, narrow overlay), and either could silently drop the `(openOriginal)` binding.
  describe('the original-article link, through the real template wiring', () => {
    function clickOriginalLink(fixture: ReturnType<typeof boot>): void {
      const link = fixture.debugElement.query(By.css('app-reader-view a[target="_blank"]'));
      expect(link).not.toBeNull();
      link.triggerEventHandler('click', null);
      fixture.detectChanges();
    }

    it('marks viewed via the narrow full-screen overlay reader-view', () => {
      // Default test layout is narrow (isWide() is false), so the shell renders
      // the @else branch's overlay <app-reader-view> (reader-shell.component.html:157).
      const fixture = boot({ isHidden: true, url: 'https://example.com/story' });
      qp.next(convertToParamMap({ entry: '1' }));
      fixture.detectChanges();
      // The on-open effect's own PATCH fails and rolls isViewed back to false,
      // so the link click below is the one exercising the wiring under test.
      ctrl
        .expectOne('https://api.test/api/entries/1/state')
        .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
      fixture.detectChanges();

      clickOriginalLink(fixture);

      const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
      expect(testRequest.request.body).toEqual({ isViewed: true });
    });

    it('marks viewed via the wide split-pane reader-view', () => {
      // Force the wide split-pane layout so the shell renders the @if branch's
      // <app-reader-view> (reader-shell.component.html:112) instead of the overlay.
      const fixture = boot({ isHidden: true, url: 'https://example.com/story' });
      (fixture.componentInstance.screen as unknown as { isWide: () => boolean }).isWide = () =>
        true;
      fixture.componentInstance.layout.set('pane');
      qp.next(convertToParamMap({ entry: '1' }));
      fixture.detectChanges();
      expect(fixture.componentInstance.paneMode()).toBe(true);
      ctrl
        .expectOne('https://api.test/api/entries/1/state')
        .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
      fixture.detectChanges();

      clickOriginalLink(fixture);

      const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
      expect(testRequest.request.body).toEqual({ isViewed: true });
    });
  });

  describe('wide desktop searches (#607)', () => {
    const savedAngular: SavedSearchWire = {
      id: 9,
      slug: '9-angular',
      term: 'angular',
      wholeWord: false,
      phrase: false,
      position: 0,
      unreadEntryIds: [],
      memberCount: 0,
      includeInDigest: false,
    };

    function selectSavedAngular(fixture: ReturnType<typeof boot>) {
      fixture.componentInstance.savedSearchesStore.load();
      ctrl
        .expectOne('https://api.test/api/saved-searches')
        .flush({ savedSearches: [savedAngular] });
      pp.next(convertToParamMap({ savedSearch: '9-angular' }));
      fixture.detectChanges();
    }

    it.each(['magazine', 'list', 'pane'] as const)(
      'uses the selected %s layout for a single saved search',
      (layout) => {
        const fixture = boot();
        screen.isWide.set(true);
        fixture.componentInstance.layout.set(layout);

        selectSavedAngular(fixture);
        ctrl
          .expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches/9')
          .flush({ entries: [{ ...entry, isHidden: true, isViewed: true }], nextCursor: null });
        answerStates(entry);
        fixture.detectChanges();

        // A saved search is not a direct search, so it never opens the search
        // pane: it uses the selected layout and only splits under a pane layout.
        expect(fixture.componentInstance.splitView()).toBe(layout === 'pane');
        expect(fixture.nativeElement.querySelector('app-sidebar input').value).toBe('');
        expect(fixture.nativeElement.querySelector('.rows.magazine') !== null).toBe(
          layout === 'magazine',
        );

        qp.next(convertToParamMap({ entry: '1' }));
        fixture.detectChanges();
        expect(fixture.componentInstance.articleFullscreen()).toBe(layout !== 'pane');
        expect(answerRelatedArticles()).toBe(1);
        ctrl.verify();
      },
    );

    it('keeps a direct search in the magazine planner, switching from a saved search of the same term', () => {
      const fixture = boot();
      screen.isWide.set(true);
      fixture.componentInstance.layout.set('magazine');

      selectSavedAngular(fixture);
      ctrl
        .match((request) => request.url === 'https://api.test/api/entries/saved-searches/9')
        .forEach((testRequest) => testRequest.flush({ entries: [entry], nextCursor: null }));
      fixture.detectChanges();
      expect(fixture.componentInstance.splitView()).toBe(false);
      expect(fixture.nativeElement.querySelector('app-sidebar input').value).toBe('');
      expect(fixture.nativeElement.querySelector('.rows.magazine') !== null).toBe(true);

      pp.next(convertToParamMap({}));
      qp.next(convertToParamMap({ q: 'angular' }));
      fixture.detectChanges();
      ctrl
        .match((request) => request.url === 'https://api.test/api/entries/search')
        .forEach((testRequest) => testRequest.flush({ entries: [entry], nextCursor: null }));
      answerStates(entry);
      fixture.detectChanges();
      expect(fixture.componentInstance.splitView()).toBe(false);
      expect(fixture.nativeElement.querySelector('app-sidebar input').value).toBe('angular');
      expect(fixture.nativeElement.querySelector('.rows.magazine') !== null).toBe(true);
      ctrl.verify();
    });

    it('uses the split reader under the list layout and leaves it when search clears', () => {
      const fixture = boot();
      screen.isWide.set(true);
      fixture.componentInstance.layout.set('list');

      qp.next(convertToParamMap({ q: 'angular' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [{ ...entry, isHidden: true, isViewed: true }], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.paneMode()).toBe(false);
      expect(fixture.componentInstance.splitView()).toBe(true);
      expect(
        fixture.nativeElement.querySelector('.main.split .reader .placeholder'),
      ).not.toBeNull();

      qp.next(convertToParamMap({ q: 'angular', entry: '1' }));
      fixture.detectChanges();

      expect(fixture.componentInstance.articleFullscreen()).toBe(false);
      expect(
        fixture.nativeElement.querySelector('.main.split .reader h1.title')?.textContent,
      ).toContain('e1');
      expect(fixture.nativeElement.querySelector('.article-overlay')).toBeNull();

      qp.next(convertToParamMap({}));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.splitView()).toBe(false);
      expect(fixture.nativeElement.querySelector('.main.split')).toBeNull();
      expect(fixture.nativeElement.querySelector('app-entry-row')).not.toBeNull();
    });
  });

  describe('the split-pane resize handle (#810)', () => {
    it('mounts a keyboard-operable separator between the panes in split view', () => {
      const fixture = boot();
      screen.isWide.set(true);
      fixture.componentInstance.layout.set('pane');
      fixture.detectChanges();

      const handle = fixture.nativeElement.querySelector('.main.split .pane-divider');
      expect(handle).not.toBeNull();
      expect(handle.getAttribute('role')).toBe('separator');
      expect(handle.getAttribute('aria-orientation')).toBe('vertical');
      ctrl.verify();
    });

    it('shows the placeholder when nothing is open', () => {
      const fixture = boot();
      screen.isWide.set(true);
      fixture.componentInstance.layout.set('pane');
      fixture.detectChanges();

      const reader = fixture.nativeElement.querySelector('.main.split .reader') as HTMLElement;
      expect(reader.querySelector('.placeholder')?.textContent).toContain(
        'Select an article to read.',
      );
      expect(reader.querySelector('app-reader-view')).toBeNull();
      ctrl.verify();
    });

    it('carries no separator when the main area is not split', () => {
      const fixture = boot();
      expect(fixture.componentInstance.splitView()).toBe(false);
      expect(fixture.nativeElement.querySelector('.pane-divider')).toBeNull();
      ctrl.verify();
    });
  });

  it('fetches a deep-linked entry that is not in the loaded list', () => {
    const fixture = boot(); // initial list holds only entry id 1
    qp.next(convertToParamMap({ entry: '514-deep-linked-story' }));
    fixture.detectChanges();

    // Not in the list → the shell fetches it by the id parsed from the slug.
    const testRequest = ctrl.expectOne('https://api.test/api/entries/514');
    expect(testRequest.request.method).toBe('GET');
    // isHidden:true, isViewed:true so the on-open effect fires no state PATCH.
    testRequest.flush({
      entry: {
        ...entry,
        id: 514,
        title: 'Deep linked story',
        contentHtml: '<p>Deep linked body</p>',
        chapters: [{ startSeconds: 5, title: 'Start' }],
        transcript: null,
        isHidden: true,
        isViewed: true,
      },
      aiSummary: null,
    });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('app-reader-view')).not.toBeNull();
    // The detail response already carries the body — seed the store with it
    // rather than let the reader view issue a redundant fetch of its own.
    expect(bodyStore.seed).toHaveBeenCalledWith(
      514,
      expect.objectContaining({
        contentHtml: '<p>Deep linked body</p>',
        chapters: [{ startSeconds: 5, title: 'Start' }],
        transcript: null,
      }),
      null,
    );
    expect(answerRelatedArticles()).toBe(1);
    ctrl.verify();
  });

  it('completes a deep-linked post still pending and shows its card (#1502)', () => {
    jest.useFakeTimers();
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '514-deep-linked-post' }));
    fixture.detectChanges();
    const post = { ...entry, id: 514, titleDerived: true, isHidden: true, isViewed: true };
    ctrl
      .expectOne('https://api.test/api/entries/514')
      .flush({ entry: { ...post, pending: true, contentHtml: '<p>A post</p>' } });
    fixture.detectChanges();

    jest.advanceTimersByTime(PENDING_POLL_INTERVAL_MS);
    const completion = ctrl.expectOne('https://api.test/api/entries/complete');
    expect(completion.request.body).toEqual({ ids: [514] });
    completion.flush({ entries: [{ ...post, pending: false, linkCards: [aLinkCard()] }] });
    fixture.detectChanges();

    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('app-reader-view app-link-card-placeholder')).toBeNull();
    expect(element.querySelector('app-reader-view .link-card strong')!.textContent).toBe(
      'A shared story',
    );
    jest.useRealTimers();
  });

  it('keeps the card of a deep-linked completed post when its favourite PATCH fails (#1553)', () => {
    jest.useFakeTimers();
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '514-deep-linked-post' }));
    fixture.detectChanges();
    const post = { ...entry, id: 514, titleDerived: true, isHidden: true, isViewed: true };
    ctrl
      .expectOne('https://api.test/api/entries/514')
      .flush({ entry: { ...post, pending: true, contentHtml: '<p>A post</p>' } });
    fixture.detectChanges();
    jest.advanceTimersByTime(PENDING_POLL_INTERVAL_MS);
    ctrl
      .expectOne('https://api.test/api/entries/complete')
      .flush({ entries: [{ id: 514, pending: false, linkCards: [aLinkCard()] }] });

    const routeState = routeStateOf(fixture);
    fixture.componentInstance.entryActions.favorite(routeState.openEntry()!);
    expect(routeState.openEntry()!.isFavorite).toBe(true);
    ctrl
      .expectOne('https://api.test/api/entries/514/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    fixture.detectChanges();

    expect(routeState.openEntry()).toMatchObject({ isFavorite: false, pending: false });
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('app-reader-view app-link-card-placeholder')).toBeNull();
    expect(element.querySelector('app-reader-view .link-card')).not.toBeNull();
    expect(
      TestBed.inject(EntriesStore)
        .entries()
        .map((listed) => listed.id),
    ).toEqual([1]);
    jest.useRealTimers();
  });

  it('lets go of a deep-linked entry once a listed one is opened (#1553)', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '514-deep-linked-story' }));
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/entries/514').flush({
      entry: { ...entry, id: 514, isHidden: true, isViewed: true, contentHtml: '' },
    });
    const store = TestBed.inject(EntriesStore);
    expect(store.entry(514)?.id).toBe(514);

    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();

    expect(store.entry(514)).toBeNull();
  });

  it('keeps a post settled when a poll answer computed while a worker held it lands late (#1517)', async () => {
    jest.useFakeTimers();
    reconfigureShell([{ provide: AuthService, useValue: auth }], EntryBodyService);
    const post = { titleDerived: true, isHidden: true, isViewed: true };
    const fixture = boot({ ...post, pending: true });
    const element = fixture.nativeElement as HTMLElement;
    jest.advanceTimersByTime(PENDING_POLL_INTERVAL_MS);
    const completion = ctrl.expectOne('https://api.test/api/entries/complete');

    qp.next(convertToParamMap({ entry: '1' }));
    fixture.detectChanges();
    await Promise.resolve();
    ctrl.expectOne('https://api.test/api/entries/1').flush({
      entry: { ...entry, ...post, pending: false, contentHtml: '<p>A post</p>' },
      completed: { id: 1, pending: false },
    });
    completion.flush({ entries: [{ id: 1, pending: true }] });
    fixture.detectChanges();

    expect(element.querySelector('app-reader-view app-link-card-placeholder')).toBeNull();
    jest.advanceTimersByTime(PENDING_POLL_INTERVAL_MS);
    ctrl.expectNone('https://api.test/api/entries/complete');
    jest.useRealTimers();
  });

  it('takes a share a completion settles into the listed row and the open entry (#1551)', () => {
    jest.useFakeTimers();
    const shared = { titleDerived: true, isHidden: true, isViewed: true, share: 'link' as const };
    const fixture = boot({ ...shared, pending: true });
    qp.next(convertToParamMap({ entry: '514-shared-picture' }));
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/entries/514').flush({
      entry: { ...entry, ...shared, id: 514, pending: true, contentHtml: '<p>A post</p>' },
    });
    fixture.detectChanges();

    jest.advanceTimersByTime(PENDING_POLL_INTERVAL_MS);
    ctrl.expectOne('https://api.test/api/entries/complete').flush({
      entries: [1, 514].map((id) => ({ id, pending: false, share: 'media' })),
    });

    expect(TestBed.inject(EntriesStore).entries()[0].share).toBe('media');
    expect(routeStateOf(fixture).openEntry()?.share).toBe('media');
    jest.useRealTimers();
  });

  it('ignores a stale cold-entry fetch that resolves after navigating to another', () => {
    const fixture = boot();
    // Open cold entry A (not in the list), then jump to cold entry B before A resolves.
    qp.next(convertToParamMap({ entry: '514-a' }));
    fixture.detectChanges();
    const testRequestA = ctrl.expectOne('https://api.test/api/entries/514');
    qp.next(convertToParamMap({ entry: '600-b' }));
    fixture.detectChanges();
    const testRequestB = ctrl.expectOne('https://api.test/api/entries/600');

    // B resolves first (now open), then A resolves LATE — A must not clobber B.
    testRequestB.flush({
      entry: { ...entry, id: 600, title: 'Entry B', contentHtml: '<p>B</p>', isHidden: true },
    });
    fixture.detectChanges();
    testRequestA.flush({
      entry: { ...entry, id: 514, title: 'Entry A', contentHtml: '<p>A</p>', isHidden: true },
    });
    fixture.detectChanges();

    // The list stays mounted beneath the article overlay, so scope to the reader.
    expect(fixture.nativeElement.querySelector('app-reader-view .title')?.textContent).toContain(
      'Entry B',
    );
  });

  const refreshDone = refreshReport();

  it('scopes an all-items refresh to nothing (sweeps every due feed)', () => {
    const fixture = boot();
    fixture.componentInstance.refresh.refreshScoped();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.has('feedId')).toBe(false);
    expect(testRequest.request.params.has('tag')).toBe(false);
    testRequest.flush(refreshDone);
  });

  describe('one scoped refresh reloads the list once (#502)', () => {
    it('fires exactly one entries reload and one tags reload after the run finishes, and leaves the network exclusions alone', () => {
      const fixture = boot();

      fixture.componentInstance.refresh.refreshScoped();

      // The refresh sweep itself.
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(refreshDone);
      fixture.detectChanges();

      // Exactly one reload of each list-backing resource — the double reload
      // (slice effect + onDone) would make entries match twice here.
      // ctrl.match() removes what it finds from the open-request queue, so the
      // counts are captured once and reused below to drain them — matching
      // again would find nothing and throw.
      const entriesReloads = ctrl.match(
        (request) => request.url === 'https://api.test/api/entries',
      );
      const tagsReloads = ctrl.match((request) => request.url === 'https://api.test/api/tags');
      const subscriptionsReloads = ctrl.match(
        (request) => request.url === 'https://api.test/api/subscriptions',
      );
      const savedSearchesReloads = ctrl.match(
        (request) => request.url === 'https://api.test/api/saved-searches',
      );
      const networkExclusionReloads = ctrl.match((request) =>
        request.url.endsWith('/excluded-networks'),
      );
      expect(entriesReloads.length).toBe(1);
      expect(tagsReloads.length).toBe(1);
      expect(networkExclusionReloads).toHaveLength(0);
      expect(subscriptionsReloads.length).toBe(1);
      expect(savedSearchesReloads.length).toBe(1);

      // Drain the reload requests so verify() is clean.
      entriesReloads[0].flush({ entries: [], nextCursor: null });
      tagsReloads[0].flush({ tags: [] });
      subscriptionsReloads[0].flush(subscriptionsBody);
      savedSearchesReloads[0].flush({ savedSearches: [] });
      ctrl.verify();
    });
  });

  describe('onboarding sweep still fills progressively (#502)', () => {
    it('reloads the list on each landing slice, not only at the end', () => {
      // All subscriptions never fetched → awaitingFirstFetch() is true → the shell
      // fires the post-onboarding sweep itself (sweeping() is true for its span).
      const fixture = bootWith([{ ...SUBSCRIPTION_FIXTURE, lastFetchedAt: null }]);

      // The sweep's own refresh request.
      const refresh = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');

      // First slice: partial, more feeds still due → the list must reload now.
      // RefreshService.step() re-fires the next /api/refresh synchronously from
      // inside this flush, so it is already queued below alongside the reload.
      refresh.flush({
        ...refreshDone,
        status: 'partial',
        progress: { done: 1, total: 2 },
        fetched: 1,
        remaining: 1,
      });
      fixture.detectChanges();
      const firstSliceEntries = ctrl.match(
        (request) => request.url === 'https://api.test/api/entries',
      );
      expect(firstSliceEntries.length).toBe(1);
      firstSliceEntries[0].flush({ entries: [], nextCursor: null });
      // subs reload per slice; tags do not (they reload once at finish), so only
      // the subscriptions request is drained here.
      ctrl
        .match((request) => request.url === 'https://api.test/api/subscriptions')
        .forEach((testRequest) =>
          testRequest.flush({
            subscriptions: [{ ...SUBSCRIPTION_FIXTURE, lastFetchedAt: null }],
            favoritesCount: 0,
            unreadTotals: NO_UNREAD_TOTALS_DTO,
            socialAccounts: [],
            keptCount: 0,
          }),
        );
      // Tags must NOT reload on a partial slice — a refresh never touches them,
      // so they reload once at the finish, not once per sweep slice (#502).
      expect(ctrl.match((request) => request.url === 'https://api.test/api/tags').length).toBe(0);

      // Second slice: the sweep's poll loop re-fires /api/refresh on its own;
      // finishing it reloads again — proof the first reload was not the only one.
      const next = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
      next.flush({ ...refreshDone, progress: { done: 2, total: 2 }, fetched: 2 });
      fixture.detectChanges();

      // The finishing slice reloads once more (entries + subs + tags). match()
      // consumes the open queue, so calling it once and flushing that array proves
      // the first slice's reload was not the only one.
      const finishReloads = ctrl.match(() => true);
      expect(
        finishReloads.some((testRequest) => testRequest.request.url.endsWith('/api/entries')),
      ).toBe(true);
      // Tags reload exactly once, here at the finish — never on the partial slice above.
      expect(
        finishReloads.filter((testRequest) => testRequest.request.url.endsWith('/api/tags')).length,
      ).toBe(1);
      // Skip the cancelled ones: each store abandons a request the next slice's
      // reload supersedes, so the queue holds some that can no longer answer.
      finishReloads
        .filter((testRequest) => !testRequest.cancelled)
        .forEach((testRequest) =>
          testRequest.flush({
            entries: [],
            nextCursor: null,
            subscriptions: [{ ...SUBSCRIPTION_FIXTURE, lastFetchedAt: '2026-08-21T00:00:00Z' }],
            favoritesCount: 0,
            unreadTotals: NO_UNREAD_TOTALS_DTO,
            socialAccounts: [],
            keptCount: 0,
            tags: [],
            ...labelTallies(),
          }),
        );
      ctrl.verify();
    });
  });

  it('scopes a tag refresh to the tag id', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ tag: '3' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.componentInstance.refresh.refreshScoped();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.get('tag')).toBe('3');
    testRequest.flush(refreshDone);
  });

  it("scopes a network view's refresh to the network", () => {
    const fixture = boot();
    qp.next(convertToParamMap({ network: 'bluesky' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.componentInstance.refresh.refreshScoped();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.get('network')).toBe('bluesky');
    expect(testRequest.request.params.has('tag')).toBe(false);
    testRequest.flush(refreshDone);
  });

  it("heads a profile feed's view with the person's picture, an ordinary feed's with its favicon", () => {
    const fixture = boot();
    qp.next(convertToParamMap({ subscription: '5' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();
    const heading = () =>
      (fixture.nativeElement as HTMLElement).querySelector('app-list-header h2') as HTMLElement;
    expect(heading().querySelector('img.avatar')).toBeNull();

    TestBed.inject(SubscriptionRows).stored.update((rows) =>
      rows.map((row) =>
        row.id === 5
          ? {
              ...row,
              imageUrl: 'https://cdn.example/amy.jpg',
              social: { network: 'bluesky', accountId: null, kind: 'profile' },
            }
          : row,
      ),
    );
    fixture.detectChanges();

    expect(heading().querySelector('img.avatar')?.getAttribute('src')).toBe(
      'https://cdn.example/amy.jpg',
    );
  });

  it('scopes a subscription refresh to the underlying feed id', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ subscription: '5' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.componentInstance.refresh.refreshScoped();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    // The subscription's real feed id (55), not the subscription id (5).
    expect(testRequest.request.params.get('feedId')).toBe('55');
    testRequest.flush(refreshDone);
  });

  it('offers an edit action in the list header for the selected feed', () => {
    const fixture = boot();
    const edit = jest.spyOn(TestBed.inject(ManageActions), 'editSubscription');
    qp.next(convertToParamMap({ subscription: '5' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    const button = fixture.nativeElement.querySelector(
      '.list-header .list-edit',
    ) as HTMLButtonElement;
    expect(button).not.toBeNull();
    button.click();

    // The whole subscription, not just its id: the dialog edits the feed the
    // sidebar's own menu edits, through the same service.
    expect(edit).toHaveBeenCalledWith(expect.objectContaining({ id: 5 }));
  });

  it('offers the same edit action for the selected tag', () => {
    const fixture = boot();
    const edit = jest.spyOn(TestBed.inject(TagActions), 'editTag');
    // The header's glyph and its edit action both read the tag out of the
    // tree, so the tag has to exist there for either to appear.
    TestBed.inject(TagsStore).tags.set([
      {
        id: 3,
        name: 'Tech',
        color: null,
        icon: null,
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
    ]);
    qp.next(convertToParamMap({ tag: '3' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    (fixture.nativeElement.querySelector('.list-header .list-edit') as HTMLButtonElement).click();
    expect(edit).toHaveBeenCalledWith(expect.objectContaining({ id: 3 }));
  });

  it('leaves the slot empty for a selection that edits nothing', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'favorites' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('.list-header .list-edit')).toBeNull();
  });

  it('does not refresh from the cross-feed saved views', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'favorites' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.componentInstance.refresh.refreshScoped();
    ctrl.expectNone((request) => request.url === 'https://api.test/api/refresh');
  });

  it('reloads entries and sidebar counts when the selection changes (#664)', () => {
    jest.useFakeTimers({ now: new Date('2026-08-27T16:00:00Z') });
    const fixture = boot();
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    qp.next(convertToParamMap({ subscription: '5' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.params.get('subscription') === '5')
      .flush({ entries: [], nextCursor: null });
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      ...subscriptionsBody,
      subscriptions: [{ ...subscriptionsBody.subscriptions[0], unreadCount: 3 }],
      unreadTotals: { ...NO_UNREAD_TOTALS_DTO, allItems: 3 },
    });
    fixture.detectChanges();

    expect(TestBed.inject(SubscriptionsStore).totalUnread()).toBe(3);
    expect(fixture.nativeElement.querySelector('.empty')).not.toBeNull();
    jest.useRealTimers();
  });

  it('loads the for-you view and titles the list for it', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('view')).toBe('for-you');
    testRequest.flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.title()).toBe('For you');
  });

  it("shows each feature store's count on its sidebar badge", () => {
    featureCounts.forYou.unread.set(3);
    featureCounts.yourStream.tally.set({ available: true, unreadCount: 2, entryCount: 9 });

    const fixture = boot();

    const views = fixture.debugElement
      .queryAll(By.directive(SidebarViewsComponent))
      .map((view) => view.componentInstance as SidebarViewsComponent);
    expect(views.find((view) => view.section() === 'for-you')?.forYouUnread()).toBe(3);
    const badge = (fixture.nativeElement as HTMLElement).querySelector('.nav.your-stream .count');
    expect(badge?.textContent?.trim()).toBe('2');
  });

  it.each([true, false])('tells the sidebar whether the digest is on: %s', (digestEnabled) => {
    auth.user.update((user) => ({ ...user, mail: { enabled: true } }));
    TestBed.inject(DigestService).enabled.set(digestEnabled);

    const fixture = boot();

    const sidebar = fixture.debugElement.query(By.directive(SidebarComponent));
    expect((sidebar.componentInstance as SidebarComponent).digestOn()).toBe(digestEnabled);
  });

  it('opening a list reloads the feature counts if stale', () => {
    const fixture = boot();
    const reloads = [
      featureCounts.forYou.reloadIfStale,
      featureCounts.yourStream.reloadIfStale,
      featureCounts.notifications.reloadIfStale,
    ];
    for (const reload of reloads) expect(reload).toHaveBeenCalledTimes(1);

    qp.next(convertToParamMap({ view: 'favorites' }));
    fixture.detectChanges();

    for (const reload of reloads) expect(reload).toHaveBeenCalledTimes(2);
  });

  it('hosts the notification list for a notifications selection', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'notifications', network: 'bluesky' }));
    fixture.detectChanges();
    ctrl
      .expectOne('https://api.test/api/me/notifications?network=bluesky')
      .flush({ groups: [], nextCursor: null, scopeMissing: [], needsReconnect: [] });
    fixture.detectChanges();

    const element: HTMLElement = fixture.nativeElement;
    expect(element.querySelector('app-notification-list')).not.toBeNull();
    expect(element.querySelector('app-entry-list')).toBeNull();
    ctrl.expectNone((request) => request.url.startsWith('https://api.test/api/entries'));
  });

  // The For-You badge counts unread picks (#724), so the heading and the tab
  // must label it "unread" too — not "items" — the way All items, a tag and a
  // feed already do. Otherwise the same number is described two ways.
  it('titles the for-you count as unread, matching the sidebar badge', () => {
    localStorage.setItem('sfr.user.1.unread-only', '1');
    featureCounts.forYou.unread.set(7);
    const fixture = boot();
    TestBed.inject(RecommendationsService).report.set({
      status: 'completed',
      batchesTotal: 1,
      batchesDone: 1,
      error: null,
      background: false,
      streamedChars: 0,
      elapsedSeconds: null,
      forYou: { totalCount: 7, generatedAt: null, newestRunId: null },
    });
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    const list = fixture.debugElement.query(By.directive(EntryListComponent));
    expect(list.componentInstance.titleCount()).toEqual({ value: 7, counts: 'unread' });
  });

  it('titles the for-you count as its total when All posts is on', () => {
    const fixture = boot();
    TestBed.inject(RecommendationsService).report.set({
      status: 'completed',
      batchesTotal: 1,
      batchesDone: 1,
      error: null,
      background: false,
      streamedChars: 0,
      elapsedSeconds: null,
      forYou: { totalCount: 20, generatedAt: null, newestRunId: null },
    });
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    const list = fixture.debugElement.query(By.directive(EntryListComponent));
    expect(list.componentInstance.titleCount()).toEqual({ value: 20, counts: 'items' });
  });

  // The reader route declares DYNAMIC_TITLE, which tells the title strategy to
  // stand back — so if the reader ever stopped naming the tab, nothing else
  // would, and #549 would be back through the door built for the reader.
  it('names the browser tab after the list on screen, and what it holds', () => {
    localStorage.setItem('sfr.user.1.unread-only', '1');
    const fixture = boot();
    fixture.detectChanges();

    expect(TestBed.inject(Title).getTitle()).toBe('(2) All items | simple feed reader');
  });

  it('names the browser tab after the selected feed and its unread count', () => {
    localStorage.setItem('sfr.user.1.unread-only', '1');
    const fixture = boot();
    qp.next(convertToParamMap({ subscription: '5' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(TestBed.inject(Title).getTitle()).toBe('(2) heise | simple feed reader');
  });

  // The heading shows the same number as the tab, from the same computed — two
  // resolutions of "how much is in this list" would drift apart.
  it('hands the list heading the same count the tab shows', () => {
    localStorage.setItem('sfr.user.1.unread-only', '1');
    const fixture = boot();
    fixture.detectChanges();

    const list = fixture.debugElement.query(By.directive(EntryListComponent));
    expect(list.componentInstance.titleCount()).toEqual({ value: 2, counts: 'unread' });
  });

  // Task 5 (#1154): the heading and tab total flip with the switch — the
  // sidebar's unread number under "Only unread", the list's total otherwise.
  it('counts every post in the heading and tab when All posts is on', () => {
    const fixture = boot();
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.titleCount()).toEqual({ value: 9, counts: 'items' });
    expect(TestBed.inject(Title).getTitle()).toBe('(9) All items | simple feed reader');
  });

  it('counts every post of a feed when All posts is on', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ subscription: '5' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.titleCount()).toEqual({ value: 9, counts: 'items' });
  });

  it('counts every post of a tag when All posts is on', () => {
    const fixture = bootWith([
      {
        ...subscriptionsBody.subscriptions[0],
        tags: [{ id: 3, name: 'Tech', color: null, icon: null, position: 0, parentId: null }],
      },
    ]);
    qp.next(convertToParamMap({ tag: '3' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.titleCount()).toEqual({ value: 9, counts: 'items' });
  });

  it('switches the count when the unread switch flips', () => {
    const fixture = boot();
    TestBed.inject(UnreadFilterService).set(true);
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });

    expect(fixture.componentInstance.heading.titleCount()).toEqual({ value: 2, counts: 'unread' });
  });

  // A search names itself with its own result count, in the heading and in the
  // tab; a second count would say the same thing twice and disagree while the
  // search is in flight.
  it('leaves a search without a count of its own', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ q: 'angular' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url.startsWith('https://api.test/api/entries/search'))
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.titleCount().value).toBe(0);
  });

  it('names the browser tab after the open article, cut to what a tab shows', () => {
    const headline = 'A headline far longer than any browser tab has ever been able to show';
    const fixture = boot();
    qp.next(convertToParamMap({ entry: '514' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries/514')
      .flush({ entry: { ...entry, id: 514, title: headline, contentHtml: '<p>b</p>' } });
    fixture.detectChanges();
    // A second pass: PageTitleService's toObservable/toSignal pipeline settles
    // one tick after the entry effect writes the page.
    fixture.detectChanges();

    expect(TestBed.inject(Title).getTitle()).toBe(`${headline.slice(0, 60)}… | simple feed reader`);
  });

  // #411: the heading reuses the sidebar's translation keys and follows a
  // language switch.
  describe('translated heading (#411)', () => {
    it('titles the default list with the translated all-items label', () => {
      const fixture = boot();
      expect(fixture.componentInstance.heading.title()).toBe('All items');

      TestBed.inject(LanguageService).set('de');
      fixture.detectChanges();

      // The crux of #411: TranslocoService.translate() is one-shot, so without a
      // language signal in the computed's dependency graph the heading would
      // freeze on the English string a switch never revisits.
      expect(fixture.componentInstance.heading.title()).toBe('Alle Einträge');
    });

    it('titles the favorites list with the translated label', () => {
      const fixture = boot();
      TestBed.inject(LanguageService).set('de');
      qp.next(convertToParamMap({ view: 'favorites' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.heading.title()).toBe('Favoriten');
    });
  });

  describe('searching (#408 follow-up)', () => {
    // The spinner must appear ONLY for a search selection whose list is
    // actually in flight — entries.loading() alone is true for every list
    // load, so all four combinations are pinned to guard against a spinner
    // that lights up for an unrelated feed load.
    it('is false for a non-search selection while its list is not loading', () => {
      const fixture = boot();
      expect(fixture.componentInstance.heading.searching()).toBe(false);
    });

    it('is false for a non-search selection while its list IS loading', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ tag: '9' }));
      fixture.detectChanges();

      expect(fixture.componentInstance.selection().kind).toBe('tag');
      expect(TestBed.inject(EntriesStore).loading()).toBe(true);
      expect(fixture.componentInstance.heading.searching()).toBe(false);

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({
          entries: [],
          nextCursor: null,
        });
    });

    it('is false for a search selection once its list has finished loading', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'angular' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.heading.searching()).toBe(false);
    });

    it('is true for a search selection while its list IS loading', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'angular' }));
      fixture.detectChanges();

      expect(fixture.componentInstance.selection().kind).toBe('search');
      expect(TestBed.inject(EntriesStore).loading()).toBe(true);
      expect(fixture.componentInstance.heading.searching()).toBe(true);

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
    });

    // The regression this section closes: `selection`'s equality check once
    // reimplemented `sameSelection` inline and forgot `term`, so two search
    // selections compared equal and the reload effect never re-ran for a new term.
    it('reloads the list when the search term changes (#408 follow-up)', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'daft' }));
      fixture.detectChanges();
      ctrl
        .expectOne(
          (request) =>
            request.url === 'https://api.test/api/entries/search' &&
            request.params.get('q') === 'daft',
        )
        .flush({ entries: [{ ...entry, id: 1, title: 'daft' }], nextCursor: null });
      fixture.detectChanges();

      expect(
        TestBed.inject(EntriesStore)
          .entries()
          .map((listedEntry) => listedEntry.id),
      ).toEqual([1]);

      qp.next(convertToParamMap({ q: 'daft punk' }));
      fixture.detectChanges();

      // A second request for the new term must actually go out — this is the
      // assertion that catches the bug: with the stale comparator, no request
      // fires and the entries array (and title built from it) stay frozen.
      const secondRequest = ctrl.expectOne(
        (request) =>
          request.url === 'https://api.test/api/entries/search' &&
          request.params.get('q') === 'daft punk',
      );
      secondRequest.flush({ entries: [{ ...entry, id: 2, title: 'daft punk' }], nextCursor: null });
      fixture.detectChanges();

      expect(
        TestBed.inject(EntriesStore)
          .entries()
          .map((listedEntry) => listedEntry.id),
      ).toEqual([2]);
      expect(fixture.componentInstance.heading.title()).toContain('daft punk');
    });

    it('does not reload the list for an entry-only URL change (original comparator intent)', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'daft punk' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [{ ...entry, id: 2 }], nextCursor: null });
      fixture.detectChanges();

      // Opening an entry changes only the `entry` param, not the selection —
      // no second list request must fire.
      qp.next(convertToParamMap({ q: 'daft punk', entry: '2-daft-punk' }));
      fixture.detectChanges();

      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries/search');
    });

    it('treats two search selections with the same term as the same selection, and a different term as different', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'daft' }));
      fixture.detectChanges();
      const first = fixture.componentInstance.selection();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();

      // Same params again (e.g. a re-emit with no real change) must not be a
      // new selection reference's worth of behaviour.
      qp.next(convertToParamMap({ q: 'daft' }));
      fixture.detectChanges();
      expect(fixture.componentInstance.selection()).toBe(first);
      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries/search');

      qp.next(convertToParamMap({ q: 'daft punk' }));
      fixture.detectChanges();
      expect(fixture.componentInstance.selection()).not.toBe(first);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
    });

    it('distinguishes a search selection from a non-search selection sharing kind/id/unread', () => {
      // A search selection always has kind 'search', id null, unread false —
      // the same triple every non-search "all items" selection has too. The
      // comparator must still tell them apart via `term`.
      const fixture = boot();
      qp.next(convertToParamMap({}));
      fixture.detectChanges();
      expect(fixture.componentInstance.selection().kind).toBe('all');

      qp.next(convertToParamMap({ q: 'daft punk' }));
      fixture.detectChanges();

      expect(fixture.componentInstance.selection().kind).toBe('search');
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
    });

    it('strips the trailing whole-word-mode space from the title shown to the user', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'daft ' }));
      fixture.detectChanges();
      ctrl
        .expectOne(
          (request) =>
            request.url === 'https://api.test/api/entries/search' &&
            request.params.get('q') === 'daft ',
        )
        .flush({ entries: [{ ...entry, id: 1 }], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.heading.title()).not.toContain('daft "');
      expect(fixture.componentInstance.heading.title()).toContain('"daft"');
    });
  });

  describe('selection query params (#408 follow-up)', () => {
    // Opening/closing an article must NOT go through selectionQueryParams: it
    // does not change which list is shown, so `q` (and any other selection
    // param) must survive both the open and the close, letting a Back from an
    // article opened out of search results land back on those results.
    it('keeps q when opening an article', () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = boot();

      fixture.componentInstance.entryActions.open(entry);

      const queryParams = nav.mock.calls[0][1]?.queryParams as Record<string, unknown>;
      expect(queryParams).not.toHaveProperty('q');
    });

    it('keeps q when closing an article', () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = boot();

      fixture.componentInstance.entryActions.closeEntry();

      const queryParams = nav.mock.calls[0][1]?.queryParams as Record<string, unknown>;
      expect(queryParams).not.toHaveProperty('q');
    });

    it('opens the add-feed dialog with discovery started for a requested address', () => {
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of(undefined) } as never);
      const fixture = boot();

      fixture.componentInstance.refresh.discoverFeeds('https://blog.example/post');

      expect(open).toHaveBeenCalledWith(
        AddFeedDialogComponent,
        expect.objectContaining({
          data: { url: 'https://blog.example/post', startDiscovery: true },
        }),
      );
    });

    it('clears q along with the rest when adding a feed selects its subscription (#408)', () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'angular' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });

      const ref = { closed: of({ id: 9, lastFetchedAt: 'x' }) };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);
      fixture.componentInstance.refresh.addFeed();
      ctrl.expectOne('https://api.test/api/subscriptions').flush(subscriptionsBody);

      expect(featureCounts.forYou.load).toHaveBeenCalledTimes(1);
      expect(featureCounts.yourStream.load).toHaveBeenCalledTimes(1);
      expect(featureCounts.notifications.load).not.toHaveBeenCalled();
      expect(nav).toHaveBeenCalledWith(
        ['/'],
        expect.objectContaining({
          queryParams: {
            view: null,
            tag: null,
            network: null,
            feedKind: null,
            group: null,
            subscription: 9,
            entry: null,
            link: null,
            q: null,
            window: null,
            label: null,
            fromEntry: null,
            fromLink: null,
            savedSearch: null,
          },
        }),
      );
      ctrl
        .match(() => true)
        .forEach((testRequest) =>
          testRequest.flush({
            entries: [],
            nextCursor: null,
            states: [],
            ...labelTallies(),
          }),
        );
    });

    it('layers a search over the current list, keeping view/tag/subscription in the URL to return to (#542)', () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = boot();

      fixture.componentInstance.onSearch('angular');

      expect(nav).toHaveBeenCalledWith(
        ['/'],
        expect.objectContaining({
          queryParams: { q: 'angular', entry: null, link: null, savedSearch: null },
          queryParamsHandling: 'merge',
        }),
      );
    });

    it("onSearch('') drops only the search, so closing it returns to the list it was started from rather than All items (#542)", () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = boot();

      fixture.componentInstance.onSearch('');

      expect(nav).toHaveBeenCalledWith(
        ['/'],
        expect.objectContaining({
          queryParams: {
            q: null,
            entry: null,
            link: null,
            fromEntry: null,
            fromLink: null,
            savedSearch: null,
          },
          queryParamsHandling: 'merge',
        }),
      );
    });
  });

  describe('the way back to the article a search started from', () => {
    const BACK = '.list-header h2 .lead [aria-label="Back to article"]';

    async function searchWith(params: string): Promise<ComponentFixture<ReaderShellComponent>> {
      const fixture = boot();
      qp.next(convertToParamMap(Object.fromEntries(new URLSearchParams(params))));
      await TestBed.inject(Router).navigateByUrl(`/?${params}`);
      fixture.detectChanges();
      return fixture;
    }

    it('is offered, and a click reopens the article', async () => {
      const fixture = await searchWith('q=angular&fromEntry=12-title');
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

      (fixture.nativeElement.querySelector(BACK) as HTMLButtonElement).click();

      expect(nav).toHaveBeenCalledWith(
        ['/'],
        expect.objectContaining({
          queryParams: {
            q: null,
            entry: '12-title',
            link: null,
            fromEntry: null,
            fromLink: null,
            savedSearch: null,
          },
        }),
      );
    });

    it('is not offered on a search typed on its own', async () => {
      const fixture = await searchWith('q=angular');

      expect(fixture.nativeElement.querySelector(BACK)).toBeNull();
      expect(fixture.nativeElement.querySelector('.list-header h2 .lead').textContent).toContain(
        'search',
      );
    });

    describe('by a rightward swipe (#3212)', () => {
      const REOPENS_ARTICLE = expect.objectContaining({
        queryParams: expect.objectContaining({ q: null, entry: '12-title' }),
      });

      afterEach(() => pp.next(convertToParamMap({})));

      function dispatchTouch(target: Element, type: string, clientX: number): void {
        const touches = [{ clientX, clientY: 300 }];
        target.dispatchEvent(Object.assign(new Event(type, { bubbles: true }), { touches }));
      }

      function swipeRight(fixture: ComponentFixture<ReaderShellComponent>, start: string): void {
        const target = fixture.nativeElement.querySelector(start) as Element;
        dispatchTouch(target, 'touchstart', 20);
        dispatchTouch(target, 'touchmove', 200);
        dispatchTouch(target, 'touchend', 200);
      }

      it.each([
        ['on the phone', true],
        ['between the phone and the wide layout', false],
      ])('reopens the article %s and leaves the drawer closed', async (_width, narrow) => {
        screen.isNarrow.set(narrow);
        const fixture = await searchWith('q=angular&fromEntry=12-title');
        const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

        swipeRight(fixture, 'section.list');

        expect(nav).toHaveBeenCalledWith(['/'], REOPENS_ARTICLE);
        expect(fixture.componentInstance.sidebarOpen()).toBe(false);
      });

      it('opens the drawer on a search typed on its own', async () => {
        screen.isNarrow.set(true);
        const fixture = await searchWith('q=angular');
        const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

        swipeRight(fixture, 'section.list');

        expect(nav).not.toHaveBeenCalled();
        expect(fixture.componentInstance.sidebarOpen()).toBe(true);
      });

      it('opens the drawer from a story the sidebar opened over the search', async () => {
        screen.isNarrow.set(true);
        const fixture = await searchWith('q=angular&fromEntry=12-title');
        jest.spyOn(fixture.componentInstance.storyOverlay, 'returnsToList').mockReturnValue(false);
        pp.next(convertToParamMap({ story: '5' }));
        fixture.detectChanges();
        const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

        swipeRight(fixture, 'section.list');

        expect(nav).not.toHaveBeenCalled();
        expect(fixture.componentInstance.sidebarOpen()).toBe(true);
      });

      it('does nothing on the wide layout', async () => {
        screen.isWide.set(true);
        const fixture = await searchWith('q=angular&fromEntry=12-title');
        const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

        swipeRight(fixture, 'section.list');

        expect(nav).not.toHaveBeenCalled();
      });

      it('leaves a swipe that starts on the sidebar column alone', async () => {
        const fixture = await searchWith('q=angular&fromEntry=12-title');
        const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

        swipeRight(fixture, 'aside.sidebar');

        expect(nav).not.toHaveBeenCalled();
      });
    });
  });

  it(
    'shows no count for a search that is loading, even though entries() still ' +
      'holds the PREVIOUS list rows (#254 stale-list regression, fix round 2)',
    () => {
      const fixture = boot();
      // Establish the fixture deliberately: boot() landed one row from the 'all'
      // list, still mounted — this is #254's behaviour (load() clears nextCursor
      // synchronously but leaves the outgoing list rendered until it lands).
      expect(TestBed.inject(EntriesStore).entries().length).toBe(1);

      qp.next(convertToParamMap({ q: 'angular' }));
      fixture.detectChanges();

      // The search request is now in flight. Prove the trap is live before asserting
      // the title: entries() still holds the stale 'all' row and hasMore() reads
      // false (nextCursor already cleared) — a naive read would show "— 1" here.
      expect(TestBed.inject(EntriesStore).entries().length).toBe(1);
      expect(fixture.componentInstance.heading.hasMore()).toBe(false);
      expect(fixture.componentInstance.heading.searching()).toBe(true);

      expect(fixture.componentInstance.heading.title()).toBe('Results for "angular"');
      expect(fixture.componentInstance.heading.searchTitlePrefix()).toBe('Results for');
      expect(fixture.componentInstance.heading.searchTitleBody()).toBe('"angular"');
      expect(fixture.componentInstance.heading.searchTitleTerm()).toBe('"angular"');
      // No pill while in flight — the same trap as the dash-form count above:
      // a naive read here would show a stale/false count for a term that has
      // not answered yet.
      expect(fixture.componentInstance.heading.searchCountLabel()).toBeNull();

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
    },
  );

  it('titles a search selection with the translated term and the exact loaded count when there is no further page', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ q: 'angular' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries/search')
      .flush({ entries: [entry, { ...entry, id: 2 }], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.title()).toBe('Results for "angular" — 2');
    expect(fixture.componentInstance.heading.searchTitlePrefix()).toBe('Results for');
    expect(fixture.componentInstance.heading.searchTitleBody()).toBe('"angular" — 2');
    expect(fixture.componentInstance.heading.searchTitleTerm()).toBe('"angular"');
    expect(fixture.componentInstance.heading.searchCountLabel()).toBe('2');
  });

  it('titles a settled search with zero results as the exact count, not the loading form', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ q: 'angular' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries/search')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.searching()).toBe(false);
    expect(fixture.componentInstance.heading.title()).toBe('Results for "angular" — 0');
    expect(fixture.componentInstance.heading.searchTitleBody()).toBe('"angular" — 0');
    expect(fixture.componentInstance.heading.searchCountLabel()).toBe('0');
  });

  it('titles a search selection with a trailing + when another page exists', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ q: 'angular' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries/search')
      .flush({ entries: [entry], nextCursor: 'cursor-2' });
    fixture.detectChanges();

    expect(fixture.componentInstance.heading.title()).toBe('Results for "angular" — 1+');
    expect(fixture.componentInstance.heading.searchTitleBody()).toBe('"angular" — 1+');
    expect(fixture.componentInstance.heading.searchCountLabel()).toBe('1+');
  });

  it('reloads the for-you list when a run completes while it is open', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    TestBed.inject(RecommendationsService).completedStamp.update((stamp) => stamp + 1);
    fixture.detectChanges();

    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('view')).toBe('for-you');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('keeps the unread filter when a run completes while the for-you list is open', () => {
    localStorage.setItem('sfr.user.1.unread-only', '1');
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    TestBed.inject(RecommendationsService).completedStamp.update((stamp) => stamp + 1);
    fixture.detectChanges();

    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('unread')).toBe('1');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('does not reload another list when a for-you run completes off-screen', () => {
    const fixture = boot();
    TestBed.inject(RecommendationsService).completedStamp.update((stamp) => stamp + 1);
    fixture.detectChanges();
    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
  });

  it('recounts only For you when a run completes, whatever list is open', () => {
    const fixture = boot();
    TestBed.inject(RecommendationsService).completedStamp.update((stamp) => stamp + 1);
    fixture.detectChanges();

    expect(featureCounts.forYou.load).toHaveBeenCalledTimes(1);
    expect(featureCounts.yourStream.load).not.toHaveBeenCalled();
    expect(featureCounts.notifications.load).not.toHaveBeenCalled();
    ctrl.expectNone('https://api.test/api/subscriptions/counts');
  });

  // The run trigger lives in the list header now (#325), gated on AI being
  // ready — the same gate the sidebar's For You link uses — so a booted for-you
  // view marks readiness before it expects the button.
  function bootForYou() {
    const fixture = boot();
    TestBed.inject(AiAvailabilityService).apply({ ready: true, model: 'gpt', capabilities: null });
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();
    return fixture;
  }

  const runningReport = {
    status: 'running' as const,
    batchesTotal: 3,
    batchesDone: 1,
    error: null,
    background: false,
    streamedChars: 0,
    elapsedSeconds: null,
    forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
  };

  const failedReport = {
    status: 'failed' as const,
    batchesTotal: 3,
    batchesDone: 2,
    error: 'The AI provider at http://x/v1 failed: That provider answered with status 400.',
    background: false,
    resumable: true,
    streamedChars: 0,
    elapsedSeconds: null,
    forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
  };

  function menuItem(text: string): HTMLElement {
    const item = [...document.querySelectorAll('[role="menuitem"]')].find((menuEntry) =>
      menuEntry.textContent?.includes(text),
    ) as HTMLElement | undefined;
    expect(item).not.toBeUndefined();
    return item!;
  }

  it('withholds the run button until AI is ready', () => {
    const fixture = boot();
    qp.next(convertToParamMap({ view: 'for-you' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('.for-you-run')).toBeNull();
  });

  it('shows the run button in the list header and starts a run only after the user confirms', () => {
    const fixture = bootForYou();
    const recommendations = TestBed.inject(RecommendationsService);

    const button = fixture.nativeElement.querySelector(
      '.list-header .for-you-run',
    ) as HTMLButtonElement;
    expect(button).not.toBeNull();
    // "Refresh", not "Get recommendations" (#710): named after what it produces,
    // like every other header action. The sparkle glyph sets it apart from the
    // ordinary feed refresh, and the accessible name says which refresh this is.
    expect(button.textContent).toContain('Refresh');
    expect(button.textContent).not.toContain('Get recommendations');
    expect(button.getAttribute('aria-label')).toBe('Refresh recommendations');
    expect(button.querySelector('app-icon')?.textContent?.trim()).toBe('auto_awesome');
    // The same control the unread switch and Mark all read are, down to the
    // border: three actions in one header must not wear three chromes. It used
    // to be a filled primary button, the loudest thing in a quiet bar.
    expect(button.classList.contains('list-action')).toBe(true);
    expect(button.classList.contains('accent-outline')).toBe(false);
    expect(button.classList.contains('primary')).toBe(false);
    // The header never carries the progress caption: it is the pill's, on
    // every route, running or not (#398).
    expect(fixture.nativeElement.querySelector('.for-you-progress')).toBeNull();

    // The click only opens the confirmation: nothing is requested until it is
    // accepted, because a run is long and spends provider budget.
    button.click();
    fixture.detectChanges();
    ctrl.expectNone('https://api.test/api/recommendations/runs');

    const confirm = document.querySelector('[data-testid="confirm"]') as HTMLButtonElement;
    expect(confirm).not.toBeNull();
    confirm.click();
    fixture.detectChanges();

    ctrl.expectOne('https://api.test/api/recommendations/runs').flush(runningReport);
    fixture.detectChanges();
    expect(recommendations.running()).toBe(true);
    ctrl.expectOne('https://api.test/api/recommendations/runs/tick').flush(runningReport);
  });

  it('starts no run when the confirmation is dismissed', () => {
    const fixture = bootForYou();

    (fixture.nativeElement.querySelector('.for-you-run') as HTMLButtonElement).click();
    fixture.detectChanges();

    const cancel = [...document.querySelectorAll('app-button button')].find(
      (button) => button.textContent?.trim() === 'Cancel',
    ) as HTMLButtonElement;
    expect(cancel).not.toBeUndefined();
    cancel.click();
    fixture.detectChanges();

    ctrl.expectNone('https://api.test/api/recommendations/runs');
    expect(TestBed.inject(RecommendationsService).running()).toBe(false);
  });

  it('offers resume or start-over for a failed run, and resumes on choice', () => {
    const fixture = bootForYou();
    const recommendations = TestBed.inject(RecommendationsService);
    recommendations.report.set(failedReport);
    fixture.detectChanges();

    (fixture.nativeElement.querySelector('.for-you-run') as HTMLButtonElement).click();
    fixture.detectChanges();

    // The plain confirm never opens; the choice sheet stands in for it, and
    // nothing is requested until the user picks.
    ctrl.expectNone('https://api.test/api/recommendations/runs');
    menuItem('Resume unfinished run').click();
    fixture.detectChanges();

    ctrl.expectOne('https://api.test/api/recommendations/runs/resume').flush(runningReport);
    fixture.detectChanges();
    expect(recommendations.running()).toBe(true);
    ctrl.expectOne('https://api.test/api/recommendations/runs/tick').flush(runningReport);
  });

  it('starts a fresh run when start-over is chosen over a failed run', () => {
    const fixture = bootForYou();
    TestBed.inject(RecommendationsService).report.set(failedReport);
    fixture.detectChanges();

    (fixture.nativeElement.querySelector('.for-you-run') as HTMLButtonElement).click();
    fixture.detectChanges();

    menuItem('Start a new run').click();
    fixture.detectChanges();

    ctrl.expectOne('https://api.test/api/recommendations/runs').flush(runningReport);
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/recommendations/runs/tick').flush(runningReport);
  });

  it('goes straight to the fresh-run confirm for a failed run the server cannot resume', () => {
    const fixture = bootForYou();
    TestBed.inject(RecommendationsService).report.set({
      ...failedReport,
      error: 'Profile generation failed: No connection can build your profile.',
      resumable: false,
    });
    fixture.detectChanges();

    (fixture.nativeElement.querySelector('.for-you-run') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(document.querySelector('[role="menuitem"]')).toBeNull();
    (document.querySelector('[data-testid="confirm"]') as HTMLButtonElement).click();
    fixture.detectChanges();

    ctrl.expectOne('https://api.test/api/recommendations/runs').flush(runningReport);
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/recommendations/runs/tick').flush(runningReport);
  });

  it('replaces the run button with a stop button while a run is in flight', () => {
    const fixture = bootForYou();
    const recommendations = TestBed.inject(RecommendationsService);
    recommendations.running.set(true);
    recommendations.report.set(runningReport);
    fixture.detectChanges();

    // Only the Stop button remains — starting a second run over a live one is
    // exactly what the single toggling slot prevents — with the batch count
    // beneath it and no failure alert clutter in the header (#325).
    const buttons = [...fixture.nativeElement.querySelectorAll('.for-you-run')];
    expect(buttons.length).toBe(1);
    expect(buttons[0].querySelector('.txt')!.textContent!.trim()).toBe('Stop');
    // The count, the ETA and the bar left the LIST header in #398 and never
    // came back; a live run leaves nothing but the Stop button there. On this
    // (wide) layout they read out from the app bar instead of the pill (#435).
    expect(fixture.nativeElement.querySelector('.list-header .for-you-progress')).toBeNull();
    expect(
      fixture.nativeElement.querySelector('app-reader-header .for-you-progress'),
    ).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.list-header [role="alert"]')).toBeNull();
  });

  it('draws the refresh bar inside the app bar, and nowhere else', () => {
    const fixture = boot();
    TestBed.inject(RefreshService).running.set(true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    // Exactly one. Two bars for one refresh is #721's first symptom.
    expect(element.querySelectorAll('app-progress-hairline').length).toBe(1);
    // Inside the bar, so it travels with it — parked below, it retracted on scroll
    // and left a 2px band. The hairline gates `.bar` on `active()`, so checking the
    // rendered bar (not just the always-present host) exercises the binding.
    expect(element.querySelector('app-reader-header app-progress-hairline .bar')).not.toBeNull();
    expect(element.querySelector('.under-header app-progress-hairline')).toBeNull();
  });

  it('offers a way back to the pill only once the pill has been closed', () => {
    // A phone-layout concern: above the drawer breakpoint the app bar carries
    // the run and there is no ✕, so there is nothing to offer back (#435).
    screen.isNarrow.set(true);
    const fixture = bootForYou();
    const recommendations = TestBed.inject(RecommendationsService);
    const toast = TestBed.inject(ToastService);
    recommendations.running.set(true);
    recommendations.report.set(runningReport);
    toast.show({ message: 'stand-in for the run pill' });
    fixture.detectChanges();

    // Nothing to restore while it is on screen.
    expect(fixture.nativeElement.querySelector('.for-you-show')).toBeNull();

    toast.dismiss();
    fixture.detectChanges();

    const restore = fixture.nativeElement.querySelector('button.for-you-show') as HTMLButtonElement;
    expect(restore.classList).toContain('list-action');
    expect(restore.querySelector('.txt')!.textContent!.trim()).toBe('Show progress');

    const raise = jest.spyOn(recommendations, 'showRunPill');
    restore.click();
    expect(raise).toHaveBeenCalledTimes(1);
  });

  it('stops the run when the stop button is clicked', () => {
    const fixture = bootForYou();
    const recommendations = TestBed.inject(RecommendationsService);
    const stop = jest.spyOn(recommendations, 'stop');
    recommendations.running.set(true);
    recommendations.report.set(runningReport);
    fixture.detectChanges();

    const stopButton = fixture.nativeElement.querySelector(
      'button.for-you-run',
    ) as HTMLButtonElement;
    expect(stopButton.classList).toContain('list-action');
    stopButton.click();

    expect(stop).toHaveBeenCalledTimes(1);
  });

  // The heading names the tag, so it also carries the tag's glyph and colour —
  // the same pair the sidebar row shows. Both come from one lookup, so the two
  // can never describe different tags.
  it('hands the list the selected tag, and nothing for any other selection', () => {
    const science = {
      id: 7,
      name: 'Wissenschaft',
      color: '#c2410c',
      icon: 'science',
      position: 0,
      parentId: null,
    };
    const fixture = TestBed.createComponent(ReaderShellComponent);
    fixture.detectChanges();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(subscriptionsBody);
    ctrl.expectOne('https://api.test/api/tags').flush({ tags: [science] });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry], nextCursor: null });
    ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
      status: 'none',
      batchesTotal: null,
      batchesDone: 0,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
    fixture.detectChanges();

    const list = () =>
      fixture.debugElement.query(By.directive(EntryListComponent))
        .componentInstance as EntryListComponent;
    expect(list().titleTag()).toBeNull();

    qp.next(convertToParamMap({ tag: '7' }));
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.params.get('tag') === '7')
      .flush({ entries: [], nextCursor: null });
    fixture.detectChanges();

    expect(list().titleTag()).toEqual(science);
    expect(fixture.componentInstance.heading.title()).toBe('Wissenschaft');
  });

  it('forwards the header tap to the entry list', () => {
    const fixture = boot();
    const list = fixture.debugElement.query(By.directive(EntryListComponent))
      .componentInstance as EntryListComponent;
    const jump = jest.spyOn(list, 'scrollToTop').mockImplementation(() => undefined);

    const header = fixture.debugElement.query(By.directive(ReaderHeaderComponent))
      .componentInstance as ReaderHeaderComponent;
    header.scrollTop.emit();

    expect(jump).toHaveBeenCalledTimes(1);
  });

  describe('opening a web page from the sidebar (#2999)', () => {
    const openRequest = { method: 'POST', url: 'https://api.test/api/reader/open' };
    const button = (label: string): HTMLButtonElement =>
      [...document.querySelectorAll<HTMLButtonElement>('app-open-url-dialog footer button')].find(
        (candidate) => candidate.textContent?.trim() === label,
      )!;

    afterEach(() => TestBed.inject(Dialog).closeAll());

    /** Asks for the page through the dialog the sidebar button opens. */
    function submitAddress(): jest.SpyInstance {
      const fixture = boot();
      const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      (fixture.nativeElement as HTMLElement)
        .querySelector<HTMLButtonElement>('.tool[aria-label="Open a web page"]')!
        .click();
      TestBed.tick();
      const field = document.querySelector<HTMLInputElement>('app-open-url-dialog input')!;
      field.value = 'news.test/story';
      field.dispatchEvent(new Event('input'));
      TestBed.tick();
      button('Open').click();
      return navigate;
    }

    it('opens the page and closes the dialog', () => {
      const navigate = submitAddress();
      const request = ctrl.expectOne(openRequest);
      expect(request.request.body).toEqual({ url: 'news.test/story' });

      request.flush({ entryId: 12, link: null });

      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { entry: '12', link: null, open: null } }),
      );
      expect(document.querySelector('app-open-url-dialog')).toBeNull();
    });

    it('drops the request when the dialog is closed first', () => {
      const navigate = submitAddress();
      const request = ctrl.expectOne(openRequest);

      button('Cancel').click();

      expect(request.cancelled).toBe(true);
      expect(navigate).not.toHaveBeenCalled();
    });
  });

  describe('onboarding redirect and first sweep', () => {
    it('waits for the current user subscriptions before offering the catalog', async () => {
      catalogOffers(true);
      const tokens = TestBed.inject(TokenStore);
      tokens.set('user-a.jwt');
      const subscriptions = TestBed.inject(SubscriptionsStore);
      subscriptions.load();
      ctrl.expectOne('https://api.test/api/subscriptions').flush({
        subscriptions: [],
        favoritesCount: 0,
        unreadTotals: NO_UNREAD_TOTALS_DTO,
        socialAccounts: [],
        keptCount: 0,
        viewedCount: 0,
      });

      tokens.set('user-b.jwt');
      TestBed.tick();
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();

      const currentSubscriptions = ctrl.expectOne('https://api.test/api/subscriptions');
      ctrl.expectOne('https://api.test/api/tags').flush({ tags: [] });
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectOne('https://api.test/api/trending/followed').flush({ stories: [] });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
        status: 'none',
        batchesTotal: null,
        batchesDone: 0,
        error: null,
        background: false,
        streamedChars: 0,
        forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
      });
      ctrl.expectOne('https://api.test/api/version').flush({
        version: 'dev',
        commit: 'local',
        builtAt: '',
        latest: null,
        updateAvailable: false,
      });
      await fixture.whenStable();
      fixture.detectChanges();

      expect(nav).not.toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
      ctrl.expectNone('https://api.test/api/catalog');

      currentSubscriptions.flush({
        subscriptions: [SUBSCRIPTION_FIXTURE],
        favoritesCount: 0,
        unreadTotals: NO_UNREAD_TOTALS_DTO,
        socialAccounts: [],
        keptCount: 0,
        viewedCount: 0,
      });
      await fixture.whenStable();
      fixture.detectChanges();

      expect(nav).not.toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
      ctrl.expectNone('https://api.test/api/catalog');
    });

    it('redirects a user with no subscriptions to the picker, replacing the URL', async () => {
      catalogOffers(true);
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = bootWith([]);
      await fixture.whenStable();
      fixture.detectChanges();
      expect(nav).toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
      ctrl.expectNone('https://api.test/api/catalog');
    });

    it('does not redirect when nobody has imported a catalog yet', async () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = bootWith([]);
      await fixture.whenStable();
      fixture.detectChanges();
      expect(nav).not.toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
      ctrl.expectNone('https://api.test/api/catalog');
    });

    it('does not redirect when the subscriptions request fails (#691)', async () => {
      // A 500 leaves the store resolved with an empty list and an error set. That
      // must not read as "this user has zero subscriptions": no catalog fetch, no
      // redirect to the picker — the user stays on the reader with the error.
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      ctrl
        .expectOne('https://api.test/api/subscriptions')
        .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
      ctrl.expectOne('https://api.test/api/tags').flush({ tags: [] });
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectOne('https://api.test/api/trending/followed').flush({ stories: [] });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
        status: 'none',
        batchesTotal: null,
        batchesDone: 0,
        error: null,
        background: false,
        streamedChars: 0,
        forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
      });
      ctrl.expectOne('https://api.test/api/version').flush({
        version: 'dev',
        commit: 'local',
        builtAt: '',
        latest: null,
        updateAvailable: false,
      });
      fixture.detectChanges();
      await fixture.whenStable();
      fixture.detectChanges();

      ctrl.expectNone('https://api.test/api/catalog');
      expect(nav).not.toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
    });

    it('does not even ask for the catalog when a non-admin user has subscriptions', () => {
      // Non-admin (the default mock): a populated reader has no reason to touch
      // the catalog. Admins DO fetch it unconditionally — covered separately below.
      bootWith([{ ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' }]);
      ctrl.expectNone('https://api.test/api/catalog');
    });

    it('does not redirect when the user skipped this session, and does not fetch the catalog', async () => {
      TestBed.inject(OnboardingSkip).remember();
      catalogOffers(true);
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = bootWith([]);
      await fixture.whenStable();
      ctrl.expectNone('https://api.test/api/catalog');
      expect(nav).not.toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
    });

    it('sweeps once when subscriptions exist that have never been fetched', () => {
      const run = jest
        .spyOn(TestBed.inject(RefreshService), 'run')
        .mockImplementation(() => undefined);
      bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: null },
        { ...SUBSCRIPTION_FIXTURE, id: 2, feedId: 12, lastFetchedAt: null },
      ]);
      expect(run).toHaveBeenCalledTimes(1);
    });

    it('does not sweep when every subscription has been fetched before', () => {
      const run = jest
        .spyOn(TestBed.inject(RefreshService), 'run')
        .mockImplementation(() => undefined);
      bootWith([{ ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' }]);
      expect(run).not.toHaveBeenCalled();
    });

    it('shows the counted fetch banner while the onboarding sweep runs', () => {
      const fixture = bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: null },
        { ...SUBSCRIPTION_FIXTURE, id: 2, feedId: 12, lastFetchedAt: null },
      ]);
      // The sweep fired a real refresh; a partial slice keeps it running, so the
      // counted banner shows this-much-done.
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush({
          ...refreshDone,
          status: 'partial',
          progress: { done: 1, total: 2 },
          remaining: 1,
          fetched: 1,
        });
      fixture.detectChanges();
      const banner = (fixture.nativeElement as HTMLElement).querySelector('.fetch-banner');
      expect(banner).not.toBeNull();
      expect(banner!.textContent).toContain('1 of 2');
      // The partial re-armed the poll; finish it so the sweep completes.
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(refreshDone);
    });

    it('does not reshow the fetch banner on a later refresh once the sweep has landed', () => {
      const fixture = bootWith([{ ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: null }]);
      // Complete the onboarding sweep successfully → the banner window closes.
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(refreshDone);
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).querySelector('.fetch-banner')).toBeNull();

      // A later manual refresh (the sidebar button) must NOT bring the counted
      // banner back over the now-populated reader — it belongs to the sweep only.
      fixture.componentInstance.refresh.refreshAll();
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(refreshDone);
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).querySelector('.fetch-banner')).toBeNull();
    });

    // The guard for the clause below: mid-run, with motion allowed, the counted
    // banner must still stay away. The test above only checks after the run ends
    // (`running()` false) — it would pass even if the banner showed the whole run.
    it('leaves an ordinary refresh uncounted while it is still going', () => {
      // jsdom answers "no" to every media query, so this is the motion-allowed path.
      const fixture = bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' },
      ]);
      fixture.componentInstance.refresh.refreshAll();
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush({
          ...refreshDone,
          status: 'partial',
          progress: { done: 20, total: 200 },
          remaining: 180,
          fetched: 20,
        });
      fixture.detectChanges();

      expect((fixture.nativeElement as HTMLElement).querySelector('.fetch-banner')).toBeNull();

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(refreshDone);
    });
  });

  it('reloads every count once a refresh has finished', () => {
    const fixture = boot();

    fixture.componentInstance.refresh.refreshAll();
    ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh').flush(refreshDone);
    fixture.detectChanges();

    ctrl.expectOne('https://api.test/api/subscriptions');
    expect(featureCounts.forYou.load).toHaveBeenCalledTimes(1);
    expect(featureCounts.yourStream.load).toHaveBeenCalledTimes(1);
    expect(featureCounts.notifications.load).toHaveBeenCalledTimes(1);
  });

  describe('refresh failures', () => {
    /** Boot a reader whose feeds are already fetched (no onboarding sweep), then
     *  refresh and answer with `respond`. Covers the ORDINARY refresh path — the
     *  sidebar button, a scoped refresh, add-feed — which told the user nothing before #119. */
    const refreshAnsweredWith = (respond: (request: TestRequest) => void) => {
      const fixture = bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' },
      ]);
      fixture.componentInstance.refresh.refreshAll();
      fixture.detectChanges();
      respond(ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh'));
      fixture.detectChanges();
      return {
        fixture,
        banner: () => (fixture.nativeElement as HTMLElement).querySelector('.fetch-banner'),
      };
    };

    const serverError = (request: TestRequest) =>
      request.flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

    it('tells the user a refresh failed, outside the onboarding sweep', () => {
      const { banner } = refreshAnsweredWith(serverError);

      expect(banner()?.textContent).toContain('Some feeds could not be fetched.');
    });

    // The whole point of the banner: the user must be able to act on it.
    it('refreshes again when the failure banner is retried', () => {
      const { fixture, banner } = refreshAnsweredWith(serverError);

      (banner()!.querySelector('.fetch-banner-retry') as HTMLButtonElement).click();
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/refresh')
        .flush(refreshDone);
      fixture.detectChanges();

      expect(banner()).toBeNull(); // a clean retry clears it
    });

    it('closes the failure banner without refreshing', () => {
      const { fixture, banner } = refreshAnsweredWith(serverError);
      const close = banner()!.querySelector('.fetch-banner-close') as HTMLButtonElement;
      expect(close.getAttribute('aria-label')).toBe('Dismiss');

      close.click();
      fixture.detectChanges();

      expect(banner()).toBeNull();
      ctrl.expectNone((request) => request.url === 'https://api.test/api/refresh');
    });

    it('shows the banner again on the next failure after closing it', () => {
      const { fixture, banner } = refreshAnsweredWith(serverError);
      (banner()!.querySelector('.fetch-banner-close') as HTMLButtonElement).click();
      fixture.detectChanges();

      fixture.componentInstance.refresh.refreshAll();
      serverError(ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh'));
      fixture.detectChanges();

      expect(banner()).not.toBeNull();
    });

    it('retries a failed list refresh with the list scope, not a full sweep', () => {
      const fixture = bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' },
      ]);
      qp.next(convertToParamMap({ subscription: '1' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      fixture.componentInstance.refresh.refreshScoped();
      serverError(ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh'));
      fixture.detectChanges();

      (
        (fixture.nativeElement as HTMLElement).querySelector('.fetch-banner-retry') as HTMLElement
      ).click();
      fixture.detectChanges();

      const retried = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
      expect(retried.request.params.get('feedId')).toBe('11');
      retried.flush(refreshDone);
    });

    // An aborted sweep left feeds unfetched and still due. It shared the
    // `completed` branch, so it presented exactly like a clean run.
    it('says a sweep stopped early rather than showing it as finished', () => {
      const { banner } = refreshAnsweredWith((request) =>
        request.flush({
          ...refreshDone,
          status: 'aborted',
          progress: { done: 3, total: 10 },
          remaining: 7,
          fetched: 3,
        }),
      );

      expect(banner()?.textContent).toContain('The refresh stopped early.');
    });

    it('marks the failure as an alert, not a status update', () => {
      const { banner } = refreshAnsweredWith((request) =>
        request.flush({
          ...refreshDone,
          status: 'aborted',
          progress: { done: 0, total: 4 },
          remaining: 4,
        }),
      );

      expect(banner()?.getAttribute('role')).toBe('alert');
    });

    it('stays silent when the refresh completes', () => {
      const { banner } = refreshAnsweredWith((request) => request.flush(refreshDone));

      expect(banner()).toBeNull();
    });
  });

  describe('admin empty-catalog warning', () => {
    const warning = (fixture: ComponentFixture<ReaderShellComponent>) =>
      (fixture.nativeElement as HTMLElement).querySelector('[data-testid="catalog-empty-warning"]');

    it('warns an admin that no catalog has been imported, without fetching it', async () => {
      auth.isAdmin.mockReturnValue(true);
      const fixture = bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' },
      ]);
      await fixture.whenStable();
      fixture.detectChanges();
      expect(warning(fixture)).not.toBeNull();
      expect(warning(fixture)!.querySelector('a')!.getAttribute('href')).toBe(
        '/settings/admin/catalog',
      );
      ctrl.expectNone('https://api.test/api/catalog');
    });

    it('shows an admin no warning once a catalog exists', async () => {
      auth.isAdmin.mockReturnValue(true);
      catalogOffers(true);
      const fixture = bootWith([
        { ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: '2026-07-26T10:00:00+00:00' },
      ]);
      await fixture.whenStable();
      fixture.detectChanges();
      expect(warning(fixture)).toBeNull();
      ctrl.expectNone('https://api.test/api/catalog');
    });

    it('never shows the warning to a non-admin', async () => {
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const fixture = bootWith([]);
      await fixture.whenStable();
      fixture.detectChanges();
      expect(warning(fixture)).toBeNull();
      expect(nav).not.toHaveBeenCalledWith(['/discover'], { replaceUrl: true });
    });
  });

  describe('list scroll reset', () => {
    // The rule itself is proved in list-scroll-reset.spec.ts. This proves the
    // shell starts it, which is the one thing that file cannot show: without the
    // constructor call nothing listens and the offset survives the click (#286).
    it('drops the offset of a list the user clicks', () => {
      // A bare `/` parses to the all-items list with the default (all) filter.
      const allItems: Selection = { kind: 'all', unread: false };
      bootWith([SUBSCRIPTION_FIXTURE]);
      const memory = TestBed.inject(ListScrollMemory);
      const events = TestBed.inject(Router).events as Subject<RouterEvent>;

      events.next(new NavigationStart(1, '/?tag=5', 'imperative'));
      memory.save(allItems, 300);
      events.next(new NavigationStart(2, '/', 'imperative'));

      expect(memory.read(allItems)).toBe(0);
    });
  });

  describe('loading state while the account gate is closed', () => {
    it('renders the skeleton, not the empty state, with a claimless token and no account yet', () => {
      reconfigureShell([
        { provide: AuthService, useValue: { ...auth, user: signal(undefined) } },
        provideAccountIdentity(signal(null)),
      ]);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      ctrl.expectOne('https://api.test/api/tags').flush({ tags: [] });
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectOne('https://api.test/api/trending/followed').flush({ stories: [] });
      ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
        status: 'none',
        batchesTotal: null,
        batchesDone: 0,
        error: null,
        background: false,
        streamedChars: 0,
        forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
      });
      ctrl.expectOne('https://api.test/api/version').flush({
        version: 'dev',
        commit: 'local',
        builtAt: '',
        latest: null,
        updateAvailable: false,
      });
      ctrl.expectNone((request) => request.url === 'https://api.test/api/subscriptions');
      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
      fixture.detectChanges();

      const root = fixture.nativeElement as HTMLElement;
      expect(root.querySelector('.skeleton')).toBeTruthy();
      expect(root.querySelector('.empty')).toBeFalsy();
    });
  });

  describe('drawer breakpoint driven by class, not media query', () => {
    beforeEach(() => {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [ReaderShellComponent, provideTranslocoTesting()],
        providers: [
          provideHttpClient(),
          provideHttpClientTesting(),
          provideRouter([]),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          provideTrendingCountStub(),
          provideFeatureCountStubs(featureCounts),
          {
            provide: ActivatedRoute,
            useValue: { queryParamMap: qp.asObservable(), paramMap: pp.asObservable() },
          },
          { provide: AuthService, useValue: auth },
        ],
      });
      TestBed.overrideProvider(LayoutService, {
        useValue: { isNarrow: signal(true), isWide: signal(false), isCoarse: signal(true) },
      });
    });

    it('adds is-narrow to .body when isNarrow is true and removes it when false', () => {
      const narrow = TestBed.inject(LayoutService)
        .isNarrow as import('@angular/core').Signal<boolean>;
      sessionStorage.clear();
      auth.isAdmin.mockReturnValue(false);
      qp.next(convertToParamMap({}));
      const controller = TestBed.inject(HttpTestingController);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      controller
        .match(() => true)
        .forEach((testRequest) =>
          testRequest.flush({
            subscriptions: [],
            tags: [],
            entries: [],
            savedSearches: [],
            stories: [],
            ...labelTallies(),
            favoritesCount: 0,
            unreadTotals: NO_UNREAD_TOTALS_DTO,
            socialAccounts: [],
            keptCount: 0,
            nextCursor: null,
          }),
        );
      fixture.detectChanges();

      const body = (fixture.nativeElement as HTMLElement).querySelector('.body')!;
      expect(body.classList).toContain('is-narrow');
      (narrow as import('@angular/core').WritableSignal<boolean>).set(false);
      fixture.detectChanges();
      expect(body.classList).not.toContain('is-narrow');
    });
  });

  describe('sidebar organising', () => {
    beforeEach(() => {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [ReaderShellComponent, provideTranslocoTesting()],
        providers: [
          provideHttpClient(),
          provideHttpClientTesting(),
          provideRouter([]),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          provideTrendingCountStub(),
          provideFeatureCountStubs(featureCounts),
          {
            provide: ActivatedRoute,
            useValue: { queryParamMap: qp.asObservable(), paramMap: pp.asObservable() },
          },
          { provide: AuthService, useValue: auth },
        ],
      });
      TestBed.overrideProvider(LayoutService, {
        useValue: { isNarrow: signal(true), isWide: signal(false), isCoarse: signal(true) },
      });
    });

    function bootDrawerShell(): ComponentFixture<ReaderShellComponent> {
      const controller = TestBed.inject(HttpTestingController);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      controller
        .match(() => true)
        .forEach((testRequest) =>
          testRequest.flush({
            subscriptions: [],
            tags: [],
            entries: [],
            savedSearches: [],
            stories: [],
            ...labelTallies(),
            favoritesCount: 0,
            unreadTotals: NO_UNREAD_TOTALS_DTO,
            socialAccounts: [],
            keptCount: 0,
            nextCursor: null,
          }),
        );
      fixture.detectChanges();
      return fixture;
    }

    it('pauses the drawer swipe while organising', () => {
      const fixture = bootDrawerShell();

      const swipe = fixture.debugElement
        .query(By.directive(DrawerSwipeDirective))
        .injector.get(DrawerSwipeDirective);
      expect(swipe.disabled()).toBe(false);

      fixture.componentInstance.sidebarOrganising.set(true);
      fixture.detectChanges();
      expect(swipe.disabled()).toBe(true);
    });

    describe('over an open story (#2518)', () => {
      afterEach(() => pp.next(convertToParamMap({})));

      function drawerSwipeOverStory(state: unknown): DrawerSwipeDirective {
        TestBed.inject(Location).replaceState('/trending/stories/5', '', state);
        pp.next(convertToParamMap({ story: '5' }));
        return bootDrawerShell()
          .debugElement.query(By.directive(DrawerSwipeDirective))
          .injector.get(DrawerSwipeDirective);
      }

      it('leaves the swipe to a story opened over a list, which it takes back to that list', () => {
        expect(drawerSwipeOverStory(null).disabled()).toBe(true);
      });

      it('opens the drawer from a story the sidebar opened as the root', () => {
        expect(drawerSwipeOverStory(storyRootState(5)).disabled()).toBe(false);
      });
    });

    it('resets organising when the drawer closes', () => {
      const fixture = bootDrawerShell();
      fixture.componentInstance.setSidebarOpen(true);
      fixture.componentInstance.sidebarOrganising.set(true);
      fixture.componentInstance.setSidebarOpen(false);
      expect(fixture.componentInstance.sidebarOrganising()).toBe(false);
    });

    it('closes the drawer from the sidebar close button', () => {
      const fixture = bootDrawerShell();
      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();

      (fixture.nativeElement as HTMLElement)
        .querySelector<HTMLButtonElement>('app-sidebar .close-drawer')!
        .click();
      fixture.detectChanges();

      expect(fixture.componentInstance.sidebarOpen()).toBe(false);
    });

    it('closes the drawer when the already-active entry is tapped', async () => {
      const fixture = bootDrawerShell();
      await TestBed.inject(Router).navigateByUrl('/');
      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();

      (fixture.nativeElement as HTMLElement)
        .querySelector<HTMLAnchorElement>('app-sidebar .all-head.current > a.section-link')!
        .click();
      await fixture.whenStable();

      expect(fixture.componentInstance.sidebarOpen()).toBe(false);
    });

    it('leaves organising alone on a navigation while the drawer is closed', async () => {
      const fixture = bootDrawerShell();
      fixture.componentInstance.sidebarOrganising.set(true);

      await TestBed.inject(Router).navigateByUrl('/?q=news');

      expect(fixture.componentInstance.sidebarOrganising()).toBe(true);
    });
  });

  describe('the mobile drawer and the settings menu never overlap', () => {
    beforeEach(() => {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [ReaderShellComponent, provideTranslocoTesting()],
        providers: [
          provideHttpClient(),
          provideHttpClientTesting(),
          provideRouter([]),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          provideTrendingCountStub(),
          provideFeatureCountStubs(featureCounts),
          {
            provide: ActivatedRoute,
            useValue: { queryParamMap: qp.asObservable(), paramMap: pp.asObservable() },
          },
          { provide: AuthService, useValue: auth },
        ],
      });
      TestBed.overrideProvider(LayoutService, {
        useValue: { isNarrow: signal(true), isWide: signal(false), isCoarse: signal(true) },
      });
    });

    function bootNarrow() {
      const controller = TestBed.inject(HttpTestingController);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      controller
        .match(() => true)
        .forEach((testRequest) =>
          testRequest.flush({
            subscriptions: [],
            tags: [],
            entries: [],
            savedSearches: [],
            stories: [],
            ...labelTallies(),
            favoritesCount: 0,
            unreadTotals: NO_UNREAD_TOTALS_DTO,
            socialAccounts: [],
            keptCount: 0,
            nextCursor: null,
          }),
        );
      fixture.detectChanges();
      return fixture;
    }

    function avatarButton(fixture: ComponentFixture<ReaderShellComponent>) {
      return (fixture.nativeElement as HTMLElement).querySelector(
        '[aria-haspopup="menu"]',
      ) as HTMLButtonElement;
    }

    it('closes the drawer when the settings menu opens', () => {
      const fixture = bootNarrow();
      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();

      avatarButton(fixture).click();
      fixture.detectChanges();

      expect((fixture.nativeElement as HTMLElement).querySelector('.menu')).not.toBeNull();
      expect(fixture.componentInstance.sidebarOpen()).toBe(false);
    });

    it('closes the settings menu when the drawer opens', () => {
      const fixture = bootNarrow();
      avatarButton(fixture).click();
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).querySelector('.menu')).not.toBeNull();

      fixture.componentInstance.setSidebarOpen(true);
      fixture.detectChanges();

      expect((fixture.nativeElement as HTMLElement).querySelector('.menu')).toBeNull();
    });
  });

  describe('collapsing a row out of a saved view (#478)', () => {
    // Boot the shell straight into a given view with one entry in a chosen state,
    // draining the four requests every boot fires.
    function bootInto(view: string, entryOverride: Partial<EntryDto>) {
      qp.next(convertToParamMap({ view }));
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      ctrl
        .expectOne('https://api.test/api/subscriptions')
        .flush({ ...subscriptionsBody, favoritesCount: 3, keptCount: 3, viewedCount: 3 });
      ctrl.expectOne('https://api.test/api/tags').flush({ tags: [] });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [{ ...entry, ...entryOverride }], nextCursor: null });
      answerStates({ ...entry, ...entryOverride });
      ctrl.expectOne('https://api.test/api/recommendations/runs/current').flush({
        status: 'none',
        batchesTotal: null,
        batchesDone: 0,
        error: null,
        background: false,
        streamedChars: 0,
        forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
      });
      fixture.detectChanges();
      return fixture;
    }

    function flushStatePatch() {
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/1/state')
        .flush({ state: {} });
    }

    it('collapses an un-favourited row but keeps it in the data so the plan holds', () => {
      const fixture = bootInto('favorites', { isFavorite: true });
      fixture.componentInstance.entryActions.favorite(TestBed.inject(EntriesStore).entries()[0]);
      flushStatePatch();

      expect(fixture.debugElement.injector.get(ListContext).leavingIds().has(1)).toBe(true);
      // Kept in entries() on purpose: dropping it would re-flow the magazine plan.
      expect(
        TestBed.inject(EntriesStore)
          .entries()
          .some((listedEntry) => listedEntry.id === 1),
      ).toBe(true);
    });

    it('does NOT collapse the row when the flag is toggled outside its saved view', () => {
      const fixture = bootInto('all', { isFavorite: true });
      fixture.componentInstance.entryActions.favorite(TestBed.inject(EntriesStore).entries()[0]);
      flushStatePatch();

      expect(fixture.debugElement.injector.get(ListContext).leavingIds().has(1)).toBe(false);
    });

    it('collapses a Recently-read row on un-tick and drops the viewed badge', () => {
      const fixture = bootInto('viewed', { isHidden: true, isViewed: true });
      const subscriptions = TestBed.inject(SubscriptionsStore);
      expect(subscriptions.viewedCount()).toBe(3);

      fixture.componentInstance.entryActions.toggleRead(TestBed.inject(EntriesStore).entries()[0]);
      flushStatePatch();

      expect(fixture.debugElement.injector.get(ListContext).leavingIds().has(1)).toBe(true);
      expect(subscriptions.viewedCount()).toBe(2);
    });

    it('un-collapses the row and restores the badge when the PATCH fails', () => {
      const fixture = bootInto('viewed', { isHidden: true, isViewed: true });
      const subscriptions = TestBed.inject(SubscriptionsStore);

      fixture.componentInstance.entryActions.toggleRead(TestBed.inject(EntriesStore).entries()[0]);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/1/state')
        .error(new ProgressEvent('fail'));

      expect(fixture.debugElement.injector.get(ListContext).leavingIds().has(1)).toBe(false);
      expect(subscriptions.viewedCount()).toBe(3);
    });

    it('clears the collapsed set when the selection changes', () => {
      const fixture = bootInto('favorites', { isFavorite: true });
      fixture.componentInstance.entryActions.favorite(TestBed.inject(EntriesStore).entries()[0]);
      flushStatePatch();
      expect(fixture.debugElement.injector.get(ListContext).leavingIds().has(1)).toBe(true);

      qp.next(convertToParamMap({ view: 'kept' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });

      expect(fixture.debugElement.injector.get(ListContext).leavingIds().size).toBe(0);
    });
  });

  describe('feed intro (#568)', () => {
    // Boots the shell with one subscription carrying the given intro fields
    // and selects it, so `selectedSubscription()`/`feedIntroSubscription()`
    // see it rather than the empty list `boot()` starts with.
    function mountWithSubscriptionSelected(
      overrides: {
        description: string | null;
        imageUrl: string | null;
        siteUrl: string | null;
        title?: string;
        social?: { network: string; accountId: number; kind: string };
        language?: string | null;
      },
      layout: ReadingLayout = 'magazine',
    ): HTMLElement {
      const fixture = bootWith([{ ...SUBSCRIPTION_FIXTURE, ...overrides }]);
      fixture.componentInstance.layout.set(layout);
      const id = String(SUBSCRIPTION_FIXTURE.id);
      qp.next(convertToParamMap({ subscription: id }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.params.get('subscription') === id)
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture.nativeElement as HTMLElement;
    }

    // Drives the shell to the given selection kind via the URL's query params,
    // draining the entries request it triggers. Resets the shared `qp` first: left
    // at a previous iteration's params, the next boot() would read a stale selection.
    function mountWithSelectionKind(kind: string): HTMLElement {
      qp.next(convertToParamMap({}));
      const fixture = boot();
      if (kind === 'all') return fixture.nativeElement as HTMLElement;

      const params =
        kind === 'tag' ? { tag: '7' } : kind === 'search' ? { q: 'angular' } : { view: kind };
      qp.next(convertToParamMap(params));
      fixture.detectChanges();
      const url =
        kind === 'search' ? 'https://api.test/api/entries/search' : 'https://api.test/api/entries';
      ctrl.expectOne((request) => request.url === url).flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture.nativeElement as HTMLElement;
    }

    it('shows the feed intro at the top of the list for a single-feed selection', () => {
      const host = mountWithSubscriptionSelected({
        description: 'A feed about things.',
        imageUrl: 'https://example.com/logo.png',
        siteUrl: 'https://example.com/',
      });

      expect(host.querySelector('app-feed-intro')).not.toBeNull();
    });

    it("names an unrenamed Home as the list heading does, not by the backend's title", () => {
      const host = mountWithSubscriptionSelected({
        description: null,
        imageUrl: null,
        siteUrl: 'https://bsky.app/',
        title: 'Home',
        social: { network: 'bluesky', accountId: 3, kind: 'home' },
      });

      expect(host.querySelector('app-feed-intro .title')?.textContent?.trim()).toBe('Home@bsky');
    });

    for (const layout of ['list', 'magazine'] as const) {
      it(`names the feed's language once, in the list header, in the ${layout} layout`, () => {
        const host = mountWithSubscriptionSelected(
          { description: 'About things.', imageUrl: null, siteUrl: null, language: 'es' },
          layout,
        );

        expect(host.querySelector('app-list-header .feed-language')?.textContent?.trim()).toBe(
          'Spanish',
        );
        expect(host.textContent!.match(/Spanish/g)).toHaveLength(1);
      });
    }

    it('shows no feed intro in the list layout', () => {
      // The block is a member of the magazine column — it takes that column's
      // measure and left edge. The list layout has no such measure, so the same
      // block would be a wide slab sitting on top of dense rows.
      const host = mountWithSubscriptionSelected(
        {
          description: 'A feed about things.',
          imageUrl: 'https://example.com/logo.png',
          siteUrl: 'https://example.com/',
        },
        'list',
      );

      expect(host.querySelector('app-feed-intro')).toBeNull();
    });

    it.each(['all', 'tag', 'search', 'favorites', 'kept', 'viewed', 'for-you'])(
      'shows no feed intro for the %s view',
      (view) => {
        const host = mountWithSelectionKind(view);
        expect(host.querySelector('app-feed-intro')).toBeNull();
      },
    );

    it('shows no feed intro for a feed that has none of the three values', () => {
      const host = mountWithSubscriptionSelected({
        description: null,
        imageUrl: null,
        siteUrl: null,
      });

      expect(host.querySelector('app-feed-intro')).toBeNull();
    });
  });

  describe('mark all read for a search (#581)', () => {
    // A search selects a `SelectionKind` that markReadTarget() maps to a
    // 'search' scope, so canMarkAllRead() (and thus the header button) turns
    // on without any change to the entry-list component.
    function bootWithSearchSelected() {
      const fixture = boot();
      qp.next(convertToParamMap({ q: 'climate ' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    it('calls the search mark-read endpoint with the term verbatim, then reloads entries, counts and saved searches', () => {
      const fixture = bootWithSearchSelected();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      const testRequest = ctrl.expectOne('https://api.test/api/entries/search/mark-read');
      expect(testRequest.request.method).toBe('POST');
      // The trailing space is the whole-word-match signal the backend reads
      // via SearchTermsModel::fromInput; it must reach the request body unchanged.
      expect(testRequest.request.body).toEqual({ q: 'climate ', until: expect.any(String) });
      testRequest.flush(null);

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
    });

    it('does nothing when the dialog is cancelled', () => {
      const fixture = bootWithSearchSelected();
      const ref = { closed: of('cancelled') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      ctrl.expectNone('https://api.test/api/entries/search/mark-read');
    });
  });

  describe("mark all read for a network's combined view", () => {
    it("leads the heading with the network's logo", () => {
      const fixture = boot();
      qp.next(convertToParamMap({ network: 'mastodon' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();

      const heading = (fixture.nativeElement as HTMLElement).querySelector('app-list-header h2');
      expect(heading?.querySelector('app-network-logo svg.mastodon')).not.toBeNull();
      expect(heading?.textContent).toContain('Mastodon');
    });

    it('marks the network read by name, then reloads the list and the counts', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ network: 'bluesky' }));
      fixture.detectChanges();
      const list = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
      expect(list.request.params.get('network')).toBe('bluesky');
      list.flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      const testRequest = ctrl.expectOne('https://api.test/api/entries/mark-read');
      expect(testRequest.request.body).toEqual({
        scope: 'network',
        network: 'bluesky',
        until: expect.any(String),
      });
      testRequest.flush(null);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
    });
  });

  describe('mark all read for the ranked feed (#710)', () => {
    function bootWithForYouSelected() {
      const fixture = boot();
      qp.next(convertToParamMap({ view: 'for-you' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    it('offers the action on the ranked feed at all', () => {
      const fixture = bootWithForYouSelected();

      expect(fixture.componentInstance.markRead.canMarkAllRead()).toBe(true);
    });

    it('calls the for-you endpoint, then reloads the list and the counts beside it', () => {
      const fixture = bootWithForYouSelected();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      const testRequest = ctrl.expectOne('https://api.test/api/entries/for-you/mark-read');
      expect(testRequest.request.method).toBe('POST');
      // No scope and no id: the ranked feed identifies itself.
      expect(testRequest.request.body).toEqual({ until: expect.any(String) });
      testRequest.flush(null);

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectNone('https://api.test/api/recommendations/runs/current');
    });

    it('drops the for-you badge at once and recounts after marking all read', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ view: 'for-you' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();
      expect(featureCounts.forYou.markListRead).toHaveBeenCalledTimes(1);
      expect(featureCounts.forYou.load).not.toHaveBeenCalled();

      ctrl.expectOne('https://api.test/api/entries/for-you/mark-read').flush(null);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectNone('https://api.test/api/recommendations/runs/current');

      expect(featureCounts.forYou.load).toHaveBeenCalledTimes(1);
    });

    // A watermark is what the feed and tag scopes move; this list must never
    // reach that endpoint (#665, and the reason the backend split them).
    it('never falls back to the watermark endpoint', () => {
      const fixture = bootWithForYouSelected();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      ctrl.expectNone('https://api.test/api/entries/mark-read');
      ctrl.expectOne('https://api.test/api/entries/for-you/mark-read').flush(null);
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      ctrl.expectNone('https://api.test/api/recommendations/runs/current');
    });

    // The lag the user saw was the mark-read round trip: nothing showed the
    // wait until its response reloaded the list. The cue must rise on confirm.
    it('raises the list loading cue on confirm, before the mark-read resolves', () => {
      const fixture = bootWithForYouSelected();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);
      expect(TestBed.inject(EntriesStore).loading()).toBe(false);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      ctrl.expectOne('https://api.test/api/entries/for-you/mark-read');
      expect(TestBed.inject(EntriesStore).loading()).toBe(true);
    });
  });

  describe('titling the combined saved-search list (#769)', () => {
    function bootWithSavedSearches(saved: SavedSearchWire[]) {
      const fixture = boot();
      fixture.componentInstance.savedSearchesStore.load();
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: saved });
      qp.next(convertToParamMap({ view: 'saved-searches' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    it('titles the combined saved-search list with the sidebar label', () => {
      const fixture = bootWithSavedSearches([]);

      expect(fixture.componentInstance.heading.title()).toBe('Saved searches');
    });

    it('counts the same unread total the sidebar row shows', () => {
      localStorage.setItem('sfr.user.1.unread-only', '1');
      const fixture = bootWithSavedSearches([
        {
          id: 1,
          slug: '1-a',
          term: 'a',
          wholeWord: false,
          phrase: false,
          position: 0,
          unreadEntryIds: [1, 2],
          memberCount: 2,
          includeInDigest: false,
        },
        {
          id: 2,
          slug: '2-b',
          term: 'b',
          wholeWord: false,
          phrase: false,
          position: 1,
          unreadEntryIds: [3, 4, 5],
          memberCount: 5,
          includeInDigest: false,
        },
      ]);

      expect(fixture.componentInstance.heading.titleCount()).toEqual({
        value: 5,
        counts: 'unread',
      });
    });

    it('counts the combined member total when All posts is on', () => {
      const fixture = bootWithSavedSearches([
        {
          id: 1,
          slug: '1-a',
          term: 'a',
          wholeWord: false,
          phrase: false,
          position: 0,
          unreadEntryIds: [1, 2],
          memberCount: 4,
          includeInDigest: false,
        },
        {
          id: 2,
          slug: '2-b',
          term: 'b',
          wholeWord: false,
          phrase: false,
          position: 1,
          unreadEntryIds: [3, 4, 5],
          memberCount: 5,
          includeInDigest: false,
        },
      ]);

      expect(fixture.componentInstance.heading.titleCount()).toEqual({ value: 9, counts: 'items' });
    });
  });

  describe('a single saved search addressed by its path slug (#1118)', () => {
    const savedClimate: SavedSearchWire = {
      id: 4,
      slug: '4-climate',
      term: 'climate',
      wholeWord: true,
      phrase: false,
      position: 0,
      unreadEntryIds: [100, 101, 102],
      memberCount: 3,
      includeInDigest: false,
    };

    function bootSingleSavedSearch() {
      const fixture = boot();
      fixture.componentInstance.savedSearchesStore.load();
      ctrl
        .expectOne('https://api.test/api/saved-searches')
        .flush({ savedSearches: [savedClimate] });
      pp.next(convertToParamMap({ savedSearch: '4-climate' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches/4')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    it('keeps the unread filter on when a tag list moves to a saved search (#1126)', () => {
      localStorage.setItem('sfr.user.1.unread-only', '1');
      const fixture = boot();
      fixture.componentInstance.savedSearchesStore.load();
      ctrl
        .expectOne('https://api.test/api/saved-searches')
        .flush({ savedSearches: [savedClimate] });
      qp.next(convertToParamMap({ tag: '3' }));
      fixture.detectChanges();
      const tagList = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
      expect(tagList.request.params.get('view')).toBe('unread');
      tagList.flush({ entries: [], nextCursor: null });

      qp.next(convertToParamMap({}));
      pp.next(convertToParamMap({ savedSearch: '4-climate' }));
      fixture.detectChanges();

      const saved = ctrl.expectOne(
        (request) => request.url === 'https://api.test/api/entries/saved-searches/4',
      );
      expect(saved.request.params.get('unread')).toBe('1');
      expect(isUnreadOnly(fixture.componentInstance.selection())).toBe(true);
    });

    it('selects the single saved search by the id in its slug', () => {
      const fixture = bootSingleSavedSearch();

      expect(fixture.componentInstance.selection()).toEqual(
        expect.objectContaining({ kind: 'saved-search', id: 4, unread: false }),
      );
      expect(fixture.componentInstance.heading.activeSavedSearchId()).toBe(4);
    });

    it('titles the list with the saved search term and counts its unread total', () => {
      localStorage.setItem('sfr.user.1.unread-only', '1');
      const fixture = bootSingleSavedSearch();

      expect(fixture.componentInstance.heading.title()).toBe('climate');
      expect(fixture.componentInstance.heading.titleCount()).toEqual({
        value: 3,
        counts: 'unread',
      });
    });

    it('counts the saved search member total when All posts is on', () => {
      const fixture = boot();
      fixture.componentInstance.savedSearchesStore.load();
      ctrl
        .expectOne('https://api.test/api/saved-searches')
        .flush({ savedSearches: [{ ...savedClimate, memberCount: 6 }] });
      pp.next(convertToParamMap({ savedSearch: '4-climate' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches/4')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();

      expect(fixture.componentInstance.heading.titleCount()).toEqual({ value: 6, counts: 'items' });
    });

    it('turns on Mark all read and the unread filter', () => {
      const fixture = bootSingleSavedSearch();

      expect(fixture.componentInstance.markRead.canMarkAllRead()).toBe(true);
      const header = fixture.debugElement.query(By.directive(ListHeaderComponent))
        .componentInstance as ListHeaderComponent;
      expect(header.hasUnreadFilter()).toBe(true);
    });

    it('marks it read via its by-id endpoint, then reloads entries, counts and saved searches', () => {
      const fixture = bootSingleSavedSearch();
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      const testRequest = ctrl.expectOne('https://api.test/api/entries/saved-searches/4/mark-read');
      expect(testRequest.request.method).toBe('POST');
      expect(testRequest.request.body).toEqual({ until: expect.any(String) });
      testRequest.flush(null);

      ctrl.expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches/4');
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
    });

    it('offers a Remove that deletes the search and returns to the combined list', () => {
      const fixture = bootSingleSavedSearch();
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

      expect(fixture.componentInstance.savedSearch.current()?.id).toBe(4);
      fixture.componentInstance.savedSearch.toggle();

      ctrl.expectOne('https://api.test/api/saved-searches/4').flush(null);
      expect(nav).toHaveBeenCalledWith(['/searches/saved/all']);
    });

    /** Confirms the removal of search `id`; the DELETE stays unanswered until flushed. */
    function sendRemoval(fixture: ReturnType<typeof boot>, id: number) {
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);
      const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

      fixture.debugElement
        .query(By.directive(SidebarComponent))
        .triggerEventHandler('removeSavedSearch', id);
      const removal = ctrl.expectOne(`https://api.test/api/saved-searches/${id}`);
      return { navigate, removal };
    }

    function confirmRemoval(id: number) {
      const { navigate, removal } = sendRemoval(bootSingleSavedSearch(), id);
      removal.flush(null);
      return navigate;
    }

    it('stays on a list opened while the removal is out', () => {
      const fixture = bootSingleSavedSearch();
      const { navigate, removal } = sendRemoval(fixture, 4);

      pp.next(convertToParamMap({}));
      qp.next(convertToParamMap({ tag: '3' }));
      fixture.detectChanges();
      removal.flush(null);

      expect(navigate).not.toHaveBeenCalledWith(['/searches/saved/all']);
    });

    it('leaves the removed search when it was opened while the removal is out', () => {
      const fixture = boot();
      fixture.componentInstance.savedSearchesStore.load();
      ctrl
        .expectOne('https://api.test/api/saved-searches')
        .flush({ savedSearches: [savedClimate] });
      const { navigate, removal } = sendRemoval(fixture, 4);

      pp.next(convertToParamMap({ savedSearch: '4-climate' }));
      fixture.detectChanges();
      removal.flush(null);

      expect(navigate).toHaveBeenCalledWith(['/searches/saved/all']);
    });

    it('leaves the open list alone when another search is removed', () => {
      expect(confirmRemoval(5)).not.toHaveBeenCalled();
    });

    it('falls back to all saved searches when the open one is removed', () => {
      expect(confirmRemoval(4)).toHaveBeenCalledWith(['/searches/saved/all']);
    });
  });

  describe('the unread filter lives in localStorage (#1126)', () => {
    it('reloads the list when the switch flips, without navigating', () => {
      const fixture = boot();
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate');

      (fixture.nativeElement.querySelector('.unread-switch') as HTMLButtonElement).click();
      fixture.detectChanges();

      const testRequest = ctrl.expectOne(
        (request) => request.url === 'https://api.test/api/entries',
      );
      expect(testRequest.request.params.get('view')).toBe('unread');
      expect(localStorage.getItem('sfr.user.1.unread-only')).toBe('1');
      testRequest.flush({ entries: [], nextCursor: null });
      expect(nav).not.toHaveBeenCalled();
    });

    const emptySearch = { entries: [], nextCursor: null, matchedWords: [] };
    const isSearch = (request: HttpRequest<unknown>) =>
      request.url === 'https://api.test/api/entries/search';

    function searchFor(fixture: ComponentFixture<ReaderShellComponent>, term: string) {
      qp.next(convertToParamMap({ q: term }));
      fixture.detectChanges();
      return ctrl.expectOne(isSearch);
    }

    function flipUnreadSwitch(fixture: ComponentFixture<ReaderShellComponent>) {
      fixture.detectChanges();
      (fixture.nativeElement.querySelector('.unread-switch') as HTMLButtonElement).click();
      fixture.detectChanges();
      return ctrl.expectOne(isSearch);
    }

    it('opens a direct search on all posts, whatever the account prefers (#1922)', () => {
      localStorage.setItem('sfr.user.1.unread-only', '1');
      const fixture = boot();

      const testRequest = searchFor(fixture, 'angular');

      expect(testRequest.request.params.get('unread')).toBeNull();
      testRequest.flush(emptySearch);
    });

    it("narrows a search to unread without touching the account's preference (#1922)", () => {
      const fixture = boot();
      searchFor(fixture, 'angular').flush(emptySearch);

      const testRequest = flipUnreadSwitch(fixture);

      expect(testRequest.request.params.get('unread')).toBe('1');
      expect(localStorage.getItem('sfr.user.1.unread-only')).toBeNull();
      testRequest.flush(emptySearch);
    });

    it('opens the next search on all posts once the last one ends (#1922)', () => {
      const fixture = boot();
      searchFor(fixture, 'angular').flush(emptySearch);
      flipUnreadSwitch(fixture).flush(emptySearch);

      qp.next(convertToParamMap({}));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });

      const testRequest = searchFor(fixture, 'signals');
      expect(testRequest.request.params.get('unread')).toBeNull();
      testRequest.flush(emptySearch);
    });

    it('ignores an unread parameter in the URL', () => {
      const fixture = boot();
      qp.next(convertToParamMap({ unread: '1' }));
      fixture.detectChanges();

      expect(isUnreadOnly(fixture.componentInstance.selection())).toBe(false);
      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
    });
  });

  describe('list order (#1143)', () => {
    it('reloads a flipped list oldest first and remembers it for that list only', () => {
      const fixture = boot();

      (fixture.nativeElement.querySelector('.list-order') as HTMLButtonElement).click();
      fixture.detectChanges();
      const flipped = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
      expect(flipped.request.params.get('order')).toBe('asc');
      expect(flipped.request.params.get('cursor')).toBeNull();
      flipped.flush({ entries: [], nextCursor: null });
      expect(JSON.parse(localStorage.getItem('sfr.user.1.oldest-first-views')!)).toEqual(['all']);

      qp.next(convertToParamMap({ tag: '9' }));
      fixture.detectChanges();
      const other = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
      expect(other.request.params.get('order')).toBeNull();
      other.flush({ entries: [], nextCursor: null });
    });

    it('holds the first list load until the account is known', () => {
      auth.user.set({
        email: 'a@b.c',
        catalog: { hasEntries: false },
        mail: { enabled: false },
        preferences: { passkeyOfferAnswered: true },
      } as never);
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      expect(ctrl.match((request) => request.url === 'https://api.test/api/entries')).toHaveLength(
        0,
      );

      auth.user.set({
        id: 1,
        email: 'a@b.c',
        catalog: { hasEntries: false },
        mail: { enabled: false },
        preferences: { passkeyOfferAnswered: true },
      });
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
    });

    it('loads the list with the defaults when the account never loads', () => {
      reconfigureShell([]);
      TestBed.inject(AuthService)
        .ensureUserLoaded()
        .subscribe({ error: () => undefined });
      const fixture = TestBed.createComponent(ReaderShellComponent);
      fixture.detectChanges();
      expect(ctrl.match((request) => request.url === 'https://api.test/api/entries')).toHaveLength(
        0,
      );

      ctrl
        .expectOne('https://api.test/api/me')
        .flush('boom', { status: 500, statusText: 'Server Error' });
      fixture.detectChanges();

      const list = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
      expect(list.request.params.get('order')).toBeNull();
      expect(list.request.params.get('view')).toBe('all');
      list.flush({ entries: [], nextCursor: null });
    });
  });

  describe('mark all read for the combined saved-searches view (#769)', () => {
    function bootWithSavedSearchesSelected() {
      const fixture = boot();
      qp.next(convertToParamMap({ view: 'saved-searches' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    it('calls the saved-searches endpoint with only a watermark, then reloads entries, counts and saved searches', () => {
      const fixture = bootWithSavedSearchesSelected();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      const testRequest = ctrl.expectOne('https://api.test/api/entries/saved-searches/mark-read');
      expect(testRequest.request.method).toBe('POST');
      expect(testRequest.request.body).toEqual({ until: expect.any(String) });
      testRequest.flush(null);

      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/saved-searches')
        .flush({ entries: [], nextCursor: null });
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(markedReadCountsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
    });

    it('does nothing when the dialog is cancelled', () => {
      const fixture = bootWithSavedSearchesSelected();
      const ref = { closed: of('cancelled') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      ctrl.expectNone('https://api.test/api/entries/saved-searches/mark-read');
    });
  });

  describe("a label's list (#3228)", () => {
    const isLabeledList = (request: HttpRequest<unknown>): boolean =>
      request.url === 'https://api.test/api/entries' && request.params.get('view') === 'labeled';

    function bootWithLabelSelected() {
      const fixture = boot();
      TestBed.inject(UnreadFilterService).set(true);
      qp.next(convertToParamMap({ view: 'labeled', label: '3' }));
      fixture.detectChanges();
      const list = ctrl.expectOne(isLabeledList);
      list.flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return { fixture, list };
    }

    it('takes the shared unread switch, and flipping it there flips it everywhere', () => {
      const { fixture, list } = bootWithLabelSelected();
      expect(list.request.params.get('label')).toBe('3');
      expect(list.request.params.get('unread')).toBe('1');

      (fixture.nativeElement as HTMLElement)
        .querySelector<HTMLButtonElement>('app-list-header .unread-switch')
        ?.click();
      fixture.detectChanges();

      expect(TestBed.inject(UnreadFilterService).unreadOnly()).toBe(false);
      expect(ctrl.expectOne(isLabeledList).request.params.has('unread')).toBe(false);
    });

    it('is marked read once confirmed, then loads again with the label tallies', () => {
      const { fixture } = bootWithLabelSelected();
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.markRead.confirmMarkAllRead();

      ctrl.expectOne('https://api.test/api/entries/labeled/3/mark-read').flush(null);
      ctrl.expectOne(isLabeledList);
      ctrl.expectOne('https://api.test/api/labels');
    });
  });

  describe('marking everything above the fold as read (#1080)', () => {
    function bootUnreadView() {
      const fixture = boot();
      TestBed.inject(UnreadFilterService).set(true);
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    it('hides the marked posts in place and lands the boundary at the top, on an unread view', () => {
      const fixture = bootUnreadView();
      const api = TestBed.inject(ReaderApi);
      jest.spyOn(api, 'markEntriesRead').mockReturnValue(of(undefined));
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);
      const load = jest.spyOn(TestBed.inject(EntriesStore), 'load');
      const list = fixture.debugElement.query(By.directive(EntryListComponent))
        .componentInstance as EntryListComponent;
      const hideAboveMarked = jest
        .spyOn(list, 'hideAboveMarked')
        .mockImplementation(() => undefined);

      fixture.componentInstance.onMarkAboveRead([1, 2]);

      expect(api.markEntriesRead).toHaveBeenCalledWith([1, 2]);
      expect(hideAboveMarked).toHaveBeenCalledWith([1, 2]);
      expect(load).not.toHaveBeenCalled();
    });

    it('surfaces a failed request on the entries error banner, on an unread view', () => {
      const fixture = bootUnreadView();
      const api = TestBed.inject(ReaderApi);
      const problem = { type: 'x', title: 'Failed', status: 500 };
      jest
        .spyOn(api, 'markEntriesRead')
        .mockReturnValue(throwError(() => new HttpErrorResponse({ error: problem, status: 500 })));
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);
      const list = fixture.debugElement.query(By.directive(EntryListComponent))
        .componentInstance as EntryListComponent;
      const hideAboveMarked = jest.spyOn(list, 'hideAboveMarked');

      fixture.componentInstance.onMarkAboveRead([1, 2]);

      expect(TestBed.inject(EntriesStore).error()).toEqual(expect.objectContaining(problem));
      expect(hideAboveMarked).not.toHaveBeenCalled();
    });

    it.each([
      ['lands', (response: Subject<void>) => response.next()],
      [
        'fails',
        (response: Subject<void>) => response.error(new HttpErrorResponse({ status: 500 })),
      ],
    ])(
      'raises the mutating cue from the confirm click and lowers it once the request %s',
      (_, settle) => {
        const fixture = bootUnreadView();
        const response = new Subject<void>();
        jest.spyOn(TestBed.inject(ReaderApi), 'markEntriesRead').mockReturnValue(response);
        jest
          .spyOn(TestBed.inject(Dialog), 'open')
          .mockReturnValue({ closed: of('confirmed') } as never);

        fixture.componentInstance.onMarkAboveRead([1, 2]);
        expect(TestBed.inject(EntriesStore).mutating()).toBe(true);

        settle(response);
        response.complete();
        expect(TestBed.inject(EntriesStore).mutating()).toBe(false);
      },
    );

    it('restyles in place without a re-fetch, on an all-items view', () => {
      const fixture = boot();
      const api = TestBed.inject(ReaderApi);
      jest.spyOn(api, 'markEntriesRead').mockReturnValue(of(undefined));
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);
      const markHiddenLocally = jest.spyOn(TestBed.inject(EntryRowCache), 'markHiddenLocally');
      const load = jest.spyOn(TestBed.inject(EntriesStore), 'load');

      fixture.componentInstance.onMarkAboveRead([5, 6]);

      expect(api.markEntriesRead).toHaveBeenCalledWith([5, 6]);
      expect(markHiddenLocally).toHaveBeenCalledWith([5, 6]);
      expect(load).not.toHaveBeenCalled();
    });

    it('surfaces a failed request on the entries error banner, on an all-items view', () => {
      const fixture = boot();
      const api = TestBed.inject(ReaderApi);
      const problem = { type: 'x', title: 'Failed', status: 500 };
      jest
        .spyOn(api, 'markEntriesRead')
        .mockReturnValue(throwError(() => new HttpErrorResponse({ error: problem, status: 500 })));
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);
      const markHiddenLocally = jest.spyOn(TestBed.inject(EntryRowCache), 'markHiddenLocally');
      const load = jest.spyOn(TestBed.inject(EntriesStore), 'load');

      fixture.componentInstance.onMarkAboveRead([5, 6]);

      expect(TestBed.inject(EntriesStore).error()).toEqual(expect.objectContaining(problem));
      expect(markHiddenLocally).not.toHaveBeenCalled();
      expect(load).not.toHaveBeenCalled();
    });

    it('does nothing when the dialog is cancelled', () => {
      const fixture = boot();
      const api = TestBed.inject(ReaderApi);
      jest.spyOn(api, 'markEntriesRead').mockReturnValue(of(undefined));
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('cancelled') } as never);

      fixture.componentInstance.onMarkAboveRead([1, 2]);

      expect(api.markEntriesRead).not.toHaveBeenCalled();
    });

    it('does nothing for an empty selection, without opening the dialog', () => {
      const fixture = boot();
      const dialogOpen = jest.spyOn(TestBed.inject(Dialog), 'open');

      fixture.componentInstance.onMarkAboveRead([]);

      expect(dialogOpen).not.toHaveBeenCalled();
    });
  });

  // The Save/Remove control is a shell command rendered through the list's
  // `headerActions` outlet, so the list emits nothing and the shell owns both
  // the decision and the button. One toggle, not two one-way actions.
  describe('saving the current search (#581)', () => {
    // boot() drained the shell's own initial saved-searches load with an empty
    // set, so seed through a second real load() — the store maps the wire (ids)
    // to the view the button reads, exactly as production does.
    function bootWithSearchSelected(saved: SavedSearchWire[], searchTerm = 'climate ') {
      const fixture = boot();
      fixture.componentInstance.savedSearchesStore.load();
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: saved });
      qp.next(convertToParamMap({ q: searchTerm }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [], nextCursor: null });
      fixture.detectChanges();
      return fixture;
    }

    const savedClimate: SavedSearchWire = {
      id: 4,
      slug: '4-climate',
      term: 'climate',
      wholeWord: true,
      phrase: false,
      position: 0,
      unreadEntryIds: [100, 101],
      memberCount: 2,
      includeInDigest: false,
    };
    // The sidebar view the store derives from that wire row.
    const savedClimateView: SavedSearchDto = {
      id: 4,
      slug: '4-climate',
      term: 'climate',
      wholeWord: true,
      phrase: false,
      position: 0,
      unreadCount: 2,
      memberCount: 2,
      includeInDigest: false,
    };

    it('saves the decoded term and whole-word flag, adopts the response without reloading the list, and toasts a confirmation', () => {
      const fixture = bootWithSearchSelected([]);
      const show = jest.spyOn(TestBed.inject(ToastService), 'show');

      fixture.componentInstance.savedSearch.toggle();

      const testRequest = ctrl.expectOne('https://api.test/api/saved-searches');
      expect(testRequest.request.method).toBe('POST');
      // The trailing space is the whole-word signal; it is decoded to the mode
      // the backend stores, never sent verbatim as the term.
      expect(testRequest.request.body).toEqual({ term: 'climate', wholeWord: true, phrase: false });
      testRequest.flush({ savedSearch: savedClimate });

      // The POST already answered with the row and its matches — no re-fetch.
      ctrl.expectNone('https://api.test/api/saved-searches');
      expect(fixture.componentInstance.savedSearchesStore.savedSearches()).toEqual([
        savedClimateView,
      ]);
      expect(show).toHaveBeenCalledWith(
        expect.objectContaining({ message: 'Search saved', durationMs: CONFIRMATION_DURATION_MS }),
      );
    });

    const saveButton = (fixture: ComponentFixture<ReaderShellComponent>) =>
      (fixture.nativeElement as HTMLElement).querySelector('.save-search') as HTMLButtonElement;
    const overlay = (fixture: ComponentFixture<ReaderShellComponent>) =>
      (fixture.nativeElement as HTMLElement).querySelector(
        'app-entry-list app-loading-overlay.shown',
      );

    it('disables the button and raises the wait overlay from the click until the POST answers (#1718)', () => {
      jest.useFakeTimers();
      try {
        const fixture = bootWithSearchSelected([]);
        saveButton(fixture).click();
        fixture.detectChanges();
        const post = ctrl.expectOne('https://api.test/api/saved-searches');
        expect(saveButton(fixture).disabled).toBe(true);
        jest.advanceTimersByTime(5000);
        fixture.detectChanges();
        expect(overlay(fixture)).not.toBeNull();

        post.flush({ savedSearch: savedClimate });
        fixture.detectChanges();

        expect(overlay(fixture)).toBeNull();
        expect(saveButton(fixture).disabled).toBe(false);
      } finally {
        jest.useRealTimers();
      }
    });

    it('sends one POST however often the toggle fires while a save is out (#1718)', () => {
      const fixture = bootWithSearchSelected([]);
      fixture.componentInstance.savedSearch.toggle();
      fixture.componentInstance.savedSearch.toggle();

      const posts = ctrl.match('https://api.test/api/saved-searches');
      expect(posts).toHaveLength(1);
      posts[0].flush({ savedSearch: savedClimate });
    });

    it('saves a quoted query as a phrase, with the bare term and the phrase flag', () => {
      const fixture = bootWithSearchSelected([], '"climate change"');

      fixture.componentInstance.savedSearch.toggle();

      const testRequest = ctrl.expectOne('https://api.test/api/saved-searches');
      expect(testRequest.request.method).toBe('POST');
      // The wrapping quotes are the phrase signal; decoded to the mode the
      // backend stores, the term is saved bare and phrase is true.
      expect(testRequest.request.body).toEqual({
        term: 'climate change',
        wholeWord: false,
        phrase: true,
      });
    });

    it('removes the saved search when the current one is already saved and the removal is confirmed', () => {
      const fixture = bootWithSearchSelected([savedClimate]);
      expect(fixture.componentInstance.savedSearch.current()).toEqual(savedClimateView);
      const ref = { closed: of('confirmed') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.savedSearch.toggle();

      const testRequest = ctrl.expectOne('https://api.test/api/saved-searches/4');
      expect(testRequest.request.method).toBe('DELETE');
      testRequest.flush(null);

      ctrl.expectNone('https://api.test/api/saved-searches');
      expect(fixture.componentInstance.savedSearchesStore.savedSearches()).toEqual([]);
    });

    it('does not remove the saved search when the removal is cancelled', () => {
      const fixture = bootWithSearchSelected([savedClimate]);
      const ref = { closed: of('cancelled') };
      jest.spyOn(TestBed.inject(Dialog), 'open').mockReturnValue(ref as never);

      fixture.componentInstance.savedSearch.toggle();

      ctrl.expectNone('https://api.test/api/saved-searches/4');
      expect(fixture.componentInstance.savedSearchesStore.savedSearches()).toEqual([
        savedClimateView,
      ]);
    });

    it('removes a saved search from its menu once confirmed', () => {
      const fixture = bootWithSearchSelected([savedClimate]);
      jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: of('confirmed') } as never);

      fixture.componentInstance.savedSearch.confirmRemove(4);

      const testRequest = ctrl.expectOne('https://api.test/api/saved-searches/4');
      expect(testRequest.request.method).toBe('DELETE');
      testRequest.flush(null);
      expect(fixture.componentInstance.savedSearchesStore.savedSearches()).toEqual([]);
    });
    it('matches a saved search by its decoded pair, not by the raw term string', () => {
      // A no-break space is a whole-word signal to the decoder but never equals
      // a plain trailing space, which is what a string comparison would need.
      const fixture = bootWithSearchSelected([savedClimate], 'climate\u00a0');

      expect(fixture.componentInstance.savedSearch.current()).toEqual(savedClimateView);
    });
  });

  describe('the counts poll (#708)', () => {
    const realFetch = globalThis.fetch;

    // The steady tick reads the static change marker (#720) before it fetches.
    // A missing marker falls back to fetching, which is the behaviour these
    // tests assert; a stubbed non-ok response reaches that path deterministically.
    const countsBody = {
      subscriptions: [{ id: 5, unreadCount: 2 }],
      favoritesCount: 0,
      unreadTotals: NO_UNREAD_TOTALS_DTO,
      socialAccounts: [],
      keptCount: 0,
      viewedCount: 0,
    };

    afterEach(() => {
      jest.useRealTimers();
      globalThis.fetch = realFetch;
    });

    // The poll's interval is created while the reader is built, so the fake
    // clock has to be in place before that — installed afterwards, it would
    // never own the timer it is supposed to drive.
    beforeEach(() => {
      jest.useFakeTimers();
      globalThis.fetch = jest.fn(async () => ({ ok: false, text: async () => '' }) as Response);
    });

    it('refreshes the sidebar counts on its own while the reader is open', async () => {
      const fixture = boot();

      await jest.advanceTimersByTimeAsync(SIDEBAR_RELOAD_INTERVAL_MS);

      // The cheap counts endpoint and saved searches, with no user action between.
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush(countsBody);
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      fixture.detectChanges();
    });

    // The property that matters across #708 and #709: there is ONE number per
    // surface, held in the stores, and the sidebar badge, the list heading and
    // the tab title all read it. A tick moves the store, so it moves all three
    // at once — none of them can be refreshed and leave another behind.
    it('moves the sidebar badge, the list heading and the tab title on one tick', async () => {
      localStorage.setItem('sfr.user.1.unread-only', '1');
      const fixture = boot();
      expect(TestBed.inject(Title).getTitle()).toBe('(2) All items | simple feed reader');

      await jest.advanceTimersByTimeAsync(SIDEBAR_RELOAD_INTERVAL_MS);
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush({
        ...countsBody,
        subscriptions: [{ id: 5, unreadCount: 9 }],
        unreadTotals: { ...NO_UNREAD_TOTALS_DTO, allItems: 9 },
      });
      ctrl.expectOne('https://api.test/api/saved-searches').flush({ savedSearches: [] });
      fixture.detectChanges();

      expect(TestBed.inject(SubscriptionsStore).totalUnread()).toBe(9);
      const list = fixture.debugElement.query(By.directive(EntryListComponent));
      expect(list.componentInstance.titleCount()).toEqual({ value: 9, counts: 'unread' });
      expect(TestBed.inject(Title).getTitle()).toBe('(9) All items | simple feed reader');
    });

    it('ends with the reader, so a closed reader polls nothing', async () => {
      const fixture = boot();

      fixture.destroy();
      await jest.advanceTimersByTimeAsync(SIDEBAR_RELOAD_INTERVAL_MS * 5);

      ctrl.expectNone('https://api.test/api/subscriptions/counts');
      ctrl.expectNone('https://api.test/api/saved-searches');
    });
  });

  // Its own describe: this one needs the real clock, because a fake one hides
  // exactly the defect it is here to catch.
  describe('the counts poll and Angular zone stability (#708)', () => {
    it('leaves the zone stable, so anything awaiting the app still resolves', async () => {
      const fixture = boot();

      // A repeating timer scheduled INSIDE the Angular zone is a macrotask that
      // never finishes, so the zone never settles and every `whenStable()` in
      // the app hangs until it times out. The poll schedules outside the zone.
      await expect(fixture.whenStable()).resolves.toBeDefined();
    });
  });

  describe('the first-login passkey offer (#624)', () => {
    // jsdom has neither `PublicKeyCredential` nor `navigator.credentials` --
    // "unsupported" is what every other test in this file gets by default, so
    // only this block stubs it in, and only for the span of a test.
    function supportPasskeys(): void {
      (window as unknown as { PublicKeyCredential: unknown }).PublicKeyCredential = {};
    }

    beforeEach(() => {
      auth.user.set({
        id: 1,
        email: 'a@b.c',
        catalog: { hasEntries: false },
        mail: { enabled: false },
        preferences: { passkeyOfferAnswered: false },
      });
    });

    afterEach(() => {
      delete (window as unknown as { PublicKeyCredential?: unknown }).PublicKeyCredential;
    });

    it('shows the offer once the shell has settled, WebAuthn is available, and onboarding is not running', () => {
      supportPasskeys();
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      boot();

      expect(open).toHaveBeenCalledWith(
        PasskeyOfferDialogComponent,
        expect.objectContaining({ panelClass: 'app-dialog' }),
      );
    });

    it('does not show the offer once the account has already answered it', () => {
      supportPasskeys();
      auth.user.set({
        id: 1,
        email: 'a@b.c',
        catalog: { hasEntries: false },
        mail: { enabled: false },
        preferences: { passkeyOfferAnswered: true },
      });
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      boot();

      expect(open).not.toHaveBeenCalledWith(PasskeyOfferDialogComponent, expect.anything());
    });

    it('does not show the offer when the browser has no WebAuthn support', () => {
      // No supportPasskeys() call -- jsdom's own default.
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      boot();

      expect(open).not.toHaveBeenCalledWith(PasskeyOfferDialogComponent, expect.anything());
    });

    /**
     * A fresh testing module, not `overrideProvider` — the outer `beforeEach`
     * already injected `HttpTestingController`, which Angular refuses to override
     * past. Mirrors "drawer breakpoint driven by class" further down.
     */
    function configureAvailability(passkeySignInAvailable: boolean | null): void {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [ReaderShellComponent, provideTranslocoTesting()],
        providers: [
          provideHttpClient(),
          provideHttpClientTesting(),
          provideRouter([]),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          provideTrendingCountStub(),
          provideFeatureCountStubs(featureCounts),
          {
            provide: ActivatedRoute,
            useValue: { queryParamMap: qp.asObservable(), paramMap: pp.asObservable() },
          },
          { provide: AuthService, useValue: auth },
          { provide: LayoutService, useValue: screen },
          {
            provide: SetupService,
            useValue: {
              ensureLoaded: () => of(true),
              passkeySignInAvailable: signal(passkeySignInAvailable),
            },
          },
        ],
      });
      ctrl = TestBed.inject(HttpTestingController);
    }

    /**
     * #624 follow-up: the instance-wide toggle gates the offer the same way
     * it gates enrolment everywhere else -- offering it while sign-in cannot
     * complete would hand the account a credential it can never use.
     */
    it('does not show the offer once the instance reports passkey sign-in unavailable', () => {
      supportPasskeys();
      configureAvailability(false);
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      boot();

      expect(open).not.toHaveBeenCalledWith(PasskeyOfferDialogComponent, expect.anything());
    });

    it('does not show the offer while availability is still unknown', () => {
      supportPasskeys();
      configureAvailability(null);
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      boot();

      expect(open).not.toHaveBeenCalledWith(PasskeyOfferDialogComponent, expect.anything());
    });

    it('does not show the offer while the post-onboarding first-fetch sweep is running', () => {
      supportPasskeys();
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      // Every subscription unfetched -> awaitingFirstFetch()/sweeping() are true ->
      // the shell fires the post-onboarding sweep itself. A modal on top of it is
      // exactly what design spec §5.3 rules out.
      bootWith([{ ...SUBSCRIPTION_FIXTURE, id: 1, lastFetchedAt: null }]);

      expect(open).not.toHaveBeenCalledWith(PasskeyOfferDialogComponent, expect.anything());
    });

    it('does not show the offer to a zero-subscription account about to be redirected to /discover', () => {
      supportPasskeys();
      catalogOffers(true);
      jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      bootWith([]);

      expect(open).not.toHaveBeenCalledWith(PasskeyOfferDialogComponent, expect.anything());
    });

    it('shows the offer at most once per boot, even if the shell re-renders', () => {
      supportPasskeys();
      const open = jest
        .spyOn(TestBed.inject(Dialog), 'open')
        .mockReturnValue({ closed: new Subject() } as never);

      const fixture = boot();
      // Re-render without anything about eligibility changing.
      fixture.detectChanges();
      fixture.detectChanges();

      expect(open).toHaveBeenCalledTimes(1);
    });

    describe('any close marks the offer answered', () => {
      // The real Dialog (not spied) so the real PasskeyOfferDialogComponent renders
      // into the real overlay — these three tests prove the actual button/Escape/
      // backdrop paths reach AuthService, not just isolated component behavior.
      function container(): HTMLElement {
        return TestBed.inject(OverlayContainer).getContainerElement();
      }

      it('via the button path -- Not now, then OK', () => {
        supportPasskeys();
        boot();

        const notNow = Array.from(container().querySelectorAll('button')).find((button) =>
          button.textContent?.includes('Not now'),
        ) as HTMLButtonElement;
        notNow.click();

        // Declining marks the offer the moment state two opens.
        expect(auth.answerPasskeyOffer).toHaveBeenCalledTimes(1);

        const ok = container().querySelector<HTMLButtonElement>('[data-test="passkey-offer-ok"]')!;
        ok.click();

        expect(container().querySelector('.cdk-overlay-pane')).toBeNull();
      });

      it('via Escape, before choosing anything', () => {
        supportPasskeys();
        boot();
        expect(container().querySelector('.cdk-overlay-pane')).not.toBeNull();

        // CDK's overlay keyboard dispatcher listens on `body`, not `document`
        // (`OverlayKeyboardDispatcher`, `@angular/cdk/overlay`), and reads the
        // legacy `keyCode` field to recognise Escape (`ESCAPE = 27`,
        // `@angular/cdk/keycodes`), not `key`.
        document.body.dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
        );

        expect(auth.answerPasskeyOffer).toHaveBeenCalledTimes(1);
        expect(container().querySelector('.cdk-overlay-pane')).toBeNull();
      });

      it('via the backdrop, before choosing anything', () => {
        supportPasskeys();
        boot();
        const backdrop = container().querySelector<HTMLElement>('.cdk-overlay-backdrop')!;

        backdrop.click();

        expect(auth.answerPasskeyOffer).toHaveBeenCalledTimes(1);
        expect(container().querySelector('.cdk-overlay-pane')).toBeNull();
      });
    });
  });

  // #996: the list's error banner offers retry and dismiss; the shell must route
  // them to the store, or a wired-looking banner does nothing on click. Proven
  // through the real template binding rather than a direct store call.
  describe('new posts wiring (#3295)', () => {
    const entriesRequests = () =>
      ctrl.match((request) => request.url === 'https://api.test/api/entries');

    /** Brings the counts a poll would fetch once `arrived` posts were imported into the first feed. */
    async function receiveCounts(
      fixture: ComponentFixture<ReaderShellComponent>,
      arrived: number,
    ): Promise<void> {
      TestBed.inject(SubscriptionsStore).reloadCountsQuietly();
      const [first, ...others] = subscriptionsBody.subscriptions;
      ctrl.expectOne('https://api.test/api/subscriptions/counts').flush({
        ...subscriptionsBody,
        subscriptions: [{ ...first, newestEntryId: entry.id + arrived }, ...others],
      });
      await settle(fixture);
    }

    async function settle(fixture: ComponentFixture<ReaderShellComponent>): Promise<void> {
      fixture.detectChanges();
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    }

    /** The route's list, open while two newer posts were imported. */
    async function bootWithNewPosts() {
      const fixture = boot();
      await receiveCounts(fixture, 0);
      expect(entriesRequests()).toHaveLength(0);
      await receiveCounts(fixture, 2);
      const [freshPage, ...others] = entriesRequests();
      expect(others).toHaveLength(0);
      const newer = [entry.id + 2, entry.id + 1].map((id) => ({ ...entry, id }));
      freshPage.flush({ entries: [...newer, entry], nextCursor: null });
      await settle(fixture);
      const list = fixture.debugElement.query(By.directive(EntryListComponent));
      return { fixture, list, component: list.componentInstance as EntryListComponent };
    }

    it("hands the route's list the posts it lacks", async () => {
      const { component } = await bootWithNewPosts();

      expect(component.newPosts()).toEqual({ count: 2, more: false });
    });

    it('puts them above the list when they are asked for, with no request (#3300)', async () => {
      const { fixture, list, component } = await bootWithNewPosts();
      const listed = component.items().length;

      list.triggerEventHandler('showNewPosts');
      await settle(fixture);

      const ids = component.items().map((item) => item.id);
      expect(ids.slice(0, 2)).toEqual([entry.id + 2, entry.id + 1]);
      expect(ids).toHaveLength(listed + 2);
      expect(component.arrivedBatches()).toEqual([new Set([entry.id + 2, entry.id + 1])]);
      expect(entriesRequests()).toHaveLength(0);
      expect(component.newPosts()).toBeNull();
    });

    it('takes the offer back when it is closed, and loads nothing', async () => {
      const { fixture, list, component } = await bootWithNewPosts();

      list.triggerEventHandler('dismissNewPosts');
      await settle(fixture);

      expect(component.newPosts()).toBeNull();
      expect(entriesRequests()).toHaveLength(0);
    });
  });

  describe('error banner wiring (#996)', () => {
    it('routes the list retry and dismiss outputs to the store', () => {
      const fixture = boot();
      const store = TestBed.inject(EntriesStore);
      const retry = jest.spyOn(store, 'retry');
      const dismiss = jest.spyOn(store, 'dismissError');

      const list = fixture.debugElement.query(By.directive(EntryListComponent));
      list.triggerEventHandler('retry');
      list.triggerEventHandler('dismiss');

      expect(retry).toHaveBeenCalledTimes(1);
      expect(dismiss).toHaveBeenCalledTimes(1);
    });
  });
  describe('the page across the split ↔ full-screen switch (#2038)', () => {
    const originalResizeObserver = globalThis.ResizeObserver;

    afterEach(() => {
      globalThis.ResizeObserver = originalResizeObserver;
    });

    function openEntry(fixture: ReturnType<typeof boot>): void {
      qp.next(convertToParamMap({ entry: '1' }));
      fixture.detectChanges();
      ctrl.match(() => true);
      fixture.detectChanges();
    }

    it('remounts the article on the page over a pinned list, and back into the pane', () => {
      const fixture = boot();
      screen.isWide.set(true);
      fixture.componentInstance.layout.set('pane');
      fixture.detectChanges();
      openEntry(fixture);
      const host = fixture.nativeElement as HTMLElement;
      expect(host.querySelector('section.reader app-article-layer')!.classList).not.toContain(
        'on-page',
      );

      screen.isWide.set(false);
      fixture.detectChanges();
      expect(host.querySelector('section.list')!.classList).toContain('page-covered');
      expect(host.querySelector('.article-overlay')!.classList).not.toContain('page-covered');
      expect(host.querySelector('.article-overlay app-article-layer')!.classList).toContain(
        'on-page',
      );

      screen.isWide.set(true);
      fixture.detectChanges();
      expect(host.querySelector('section.list')!.classList).not.toContain('page-covered');
      expect(host.querySelector('section.reader app-article-layer')!.classList).not.toContain(
        'on-page',
      );
    });

    it('measures the list column off main, which keeps its box while the list is pinned', () => {
      installMockResizeObserver();
      const fixture = boot();
      const host = fixture.nativeElement as HTMLElement;
      const main = host.querySelector<HTMLElement>('.main')!;
      jest
        .spyOn(main, 'getBoundingClientRect')
        .mockReturnValue({ left: 280, width: 1160 } as DOMRect);

      MockResizeObserver.instances
        .filter((observer) => observer.targets.has(main))
        .forEach((observer) => observer.fire());

      expect(host.style.getPropertyValue('--list-column-left')).toBe('280px');
      expect(host.style.getPropertyValue('--list-column-width')).toBe('1160px');
    });
  });

  describe('link reader (#1664)', () => {
    const LINK = `${A_READER_TOKEN}~https://news.test/story`;
    const UNKNOWN_LINK = `${A_READER_TOKEN}~https://news.test/unknown`;

    function linkReaderOf(fixture: ReturnType<typeof boot>): LinkReaderComponent {
      return fixture.debugElement.query(By.directive(LinkReaderComponent)).componentInstance;
    }

    it('layers the link reader inside the reader pane over the open entry in split view', () => {
      const fixture = boot({ linkCards: [aLinkCard()] });
      openWide(fixture);
      openLink(fixture, { entry: '1', link: LINK });

      const host: HTMLElement = fixture.nativeElement;
      expect(host.querySelector('section.reader app-reader-view')).not.toBeNull();
      expect(host.querySelector('section.reader .link-overlay app-link-reader')).not.toBeNull();
      expect(linkReaderOf(fixture).returnsTo()).toBe('article');
    });

    it('opens a standalone link card as an overlay over the list on the narrow layout', () => {
      const fixture = boot({ linkCards: [aLinkCard()] });
      openLink(fixture, { link: LINK });

      const host: HTMLElement = fixture.nativeElement;
      expect(host.querySelector('.article-overlay app-link-reader')).not.toBeNull();
      expect(linkReaderOf(fixture).returnsTo()).toBe('list');
      expect(
        fixture.debugElement
          .query(By.directive(EntryListComponent))
          .componentInstance.openEntryId(),
      ).toBeNull();
    });

    it('layers a link over the open entry on the narrow layout, returning to the article', () => {
      const fixture = boot({ linkCards: [aLinkCard()] });
      openLink(fixture, { entry: '1', link: LINK });

      const overlays = (fixture.nativeElement as HTMLElement).querySelectorAll('.article-overlay');
      expect(overlays).toHaveLength(2);
      expect(overlays[0].querySelector('app-reader-view')).not.toBeNull();
      expect(overlays[1].querySelector('app-link-reader')).not.toBeNull();
      expect(linkReaderOf(fixture).returnsTo()).toBe('article');
    });

    it('returns to the article while the route names an entry that has not loaded', () => {
      const fixture = boot({ linkCards: [aLinkCard()] });
      openLink(fixture, { entry: '99', link: UNKNOWN_LINK });

      expect(routeStateOf(fixture).openEntry()).toBeNull();
      expect(linkReaderOf(fixture).returnsTo()).toBe('article');
    });

    it('closes the link reader by dropping the link and keeping the entry', () => {
      const fixture = boot({ linkCards: [aLinkCard()] });
      const nav = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      openLink(fixture, { entry: '1', link: LINK });

      linkReaderOf(fixture).back.emit();

      expect(nav).toHaveBeenCalledWith(
        [],
        expect.objectContaining({
          queryParams: { entry: '1', link: null },
          queryParamsHandling: 'merge',
        }),
      );
    });

    it('is full screen for a standalone link on the narrow layout, which disables the swipe', () => {
      const fixture = boot({ linkCards: [aLinkCard()] });
      expect(fixture.componentInstance.articleFullscreen()).toBe(false);
      openLink(fixture, { link: LINK });

      expect(fixture.componentInstance.articleFullscreen()).toBe(true);
    });

    it('finds the card of a link on a listed entry by its url, or null when none carries it', () => {
      const fixture = boot({ linkCards: [aLinkCard({ title: 'Stored card' })] });
      openLink(fixture, { link: LINK });
      expect(linkReaderOf(fixture).card()?.title).toBe('Stored card');

      openLink(fixture, { link: UNKNOWN_LINK });
      expect(linkReaderOf(fixture).card()).toBeNull();
    });

    it('prefers the card just opened over listed ones, even when no listed entry carries it', () => {
      const fixture = boot({ linkCards: [aLinkCard({ title: 'Stored card' })] });
      jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      const opened = aLinkCard({ url: 'https://news.test/clicked', title: 'Clicked card' });
      fixture.debugElement.injector.get(LinkReaderNavigation).layer(opened);

      openLink(fixture, { link: linkParam(signedUrlOf(opened)) });

      expect(linkReaderOf(fixture).card()?.title).toBe('Clicked card');
    });
  });

  describe('a page on its way from outside the reader (#3079)', () => {
    const PAGE = 'https://news.test/a';
    type Shell = ComponentFixture<ReaderShellComponent>;
    let fixture: Shell;
    let host: HTMLElement;

    const aLink = () => ({ url: PAGE, readerToken: A_READER_TOKEN });

    beforeEach(() => jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true));
    afterEach(() => TestBed.inject(Dialog).closeAll());

    function visitShell(params: Record<string, string>): void {
      fixture = boot();
      host = fixture.nativeElement;
      qp.next(convertToParamMap(params));
      fixture.detectChanges();
    }

    function visitSplitShell(params: Record<string, string>): void {
      fixture = boot();
      host = fixture.nativeElement;
      openWide(fixture);
      qp.next(convertToParamMap(params));
      fixture.detectChanges();
    }

    /** Answers the open request, then moves the address on as the router would. */
    function answerOpenUrl(opened: { entryId: number | null; link: ReturnType<typeof aLink> }) {
      ctrl.expectOne({ method: 'POST', url: 'https://api.test/api/reader/open' }).flush(opened);
      qp.next(convertToParamMap({ link: linkParam({ url: PAGE, token: A_READER_TOKEN }) }));
      fixture.detectChanges();
      ctrl.match(() => true);
      fixture.detectChanges();
    }

    it('shows the article placeholder, not the list, behind the share dialog', () => {
      visitShell({ share_url: PAGE });
      const overlay = overlays(fixture)[0];
      expect(overlay.querySelector('app-pending-reader .article-placeholder')).not.toBeNull();
      expect(overlay.classList).toContain('enters-still');
    });

    it('lets the link page take over the pending overlay without a new one', () => {
      visitShell({ open: PAGE });
      const overlay = overlays(fixture)[0];
      answerOpenUrl({ entryId: null, link: aLink() });
      expect(overlays(fixture)[0]).toBe(overlay);
      expect(overlay.querySelector('app-link-reader')).not.toBeNull();
      expect(overlay.classList).toContain('enters-still');
    });

    it('puts the pending page in the reader pane in split view', () => {
      visitSplitShell({ open: PAGE });
      expect(host.querySelector('section.reader app-pending-reader')).not.toBeNull();
      expect(host.querySelector('section.list app-entry-list')).not.toBeNull();
    });

    it('lets the link page take over the pending page in split view without a slide', () => {
      visitSplitShell({ open: PAGE });
      answerOpenUrl({ entryId: null, link: aLink() });
      expect(host.querySelector('section.reader .link-overlay')!.classList).toContain(
        'enters-still',
      );
    });

    it('swaps the pending page for the link page inside one link overlay in split view', () => {
      visitSplitShell({ open: PAGE });
      expect(host.querySelector('section.reader .link-overlay app-pending-reader')).not.toBeNull();
      const overlay = host.querySelector('section.reader .link-overlay');
      answerOpenUrl({ entryId: null, link: aLink() });
      expect(host.querySelector('section.reader .link-overlay')).toBe(overlay);
      expect(overlay!.querySelector('app-link-reader')).not.toBeNull();
    });

    it('still slides a link opened in split view with nothing pending', () => {
      visitSplitShell({ link: linkParam({ url: PAGE, token: A_READER_TOKEN }) });
      ctrl.match(() => true);
      fixture.detectChanges();
      expect(host.querySelector('section.reader .link-overlay')!.classList).not.toContain(
        'enters-still',
      );
    });

    it('slides in a later link in split view, after the one that took over has gone', () => {
      visitSplitShell({ open: PAGE });
      answerOpenUrl({ entryId: null, link: aLink() });
      openLink(fixture, { entry: String(entry.id) });
      openLink(fixture, {
        link: linkParam({ url: 'https://news.test/other', token: A_READER_TOKEN }),
      });
      expect(host.querySelector('section.reader .link-overlay')!.classList).not.toContain(
        'enters-still',
      );
    });

    it('gives the reader pane the article an open request finds in split view', () => {
      visitSplitShell({ open: PAGE });
      ctrl
        .expectOne({ method: 'POST', url: 'https://api.test/api/reader/open' })
        .flush({ entryId: entry.id, link: aLink() });
      openLink(fixture, { entry: '9999-not-loaded' });
      expect(host.querySelector('section.reader .link-overlay app-pending-reader')).not.toBeNull();
      openLink(fixture, { entry: String(entry.id) });
      expect(host.querySelector('section.reader .link-overlay')).toBeNull();
      expect(host.querySelector('section.reader app-reader-view')).not.toBeNull();
    });

    it('keeps the still entry on the overlay when the article takes over its link page', () => {
      visitShell({ open: PAGE });
      answerOpenUrl({ entryId: null, link: aLink() });
      const overlay = overlays(fixture)[0];
      openLink(fixture, { entry: String(entry.id) });
      expect(overlays(fixture)[0]).toBe(overlay);
      expect(overlay.querySelector('app-reader-view')).not.toBeNull();
      expect(overlay.classList).toContain('enters-still');
    });
  });

  describe("a Trending story's list over the list (#2329)", () => {
    const element = (fixture: ComponentFixture<ReaderShellComponent>) =>
      fixture.nativeElement as HTMLElement;

    function openStory(fixture: ComponentFixture<ReaderShellComponent>): void {
      pp.next(convertToParamMap({ story: '42' }));
      fixture.detectChanges();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/trending-stories/42')
        .flush({
          entries: [],
          nextCursor: null,
          title: 'Harbour strike',
          story: aStoryCard({ id: 42, title: 'Harbour strike', outletCount: 3 }),
          memberCount: 31,
          unreadCount: 12,
          lastOpenedAt: null,
          newEntryIds: [],
        });
      fixture.detectChanges();
    }

    const storyLayer = (fixture: ComponentFixture<ReaderShellComponent>) =>
      fixture.debugElement.query(By.directive(StoryLayerComponent))
        .componentInstance as StoryLayerComponent;

    it('marks the story in the sidebar and names the tab after it, not the list beneath', () => {
      const fixture = boot();

      openStory(fixture);

      const sidebar = fixture.debugElement.query(By.directive(SidebarComponent))
        .componentInstance as SidebarComponent;
      expect(sidebar.selection()).toEqual({ kind: 'trending-story', id: 42, unread: false });
      expect(sidebar.activeStoryId()).toBe(42);
      expect(TestBed.inject(Title).getTitle()).toContain('Harbour strike');
    });

    it("heads the story's list with its title and the server's count of its rows", () => {
      const fixture = boot();

      openStory(fixture);

      const header = element(fixture).querySelector('app-story-layer app-list-header')!;
      expect(header.querySelector('h2')?.textContent).toContain('Harbour strike');
      expect(header.querySelector('.title-count')?.textContent?.trim()).toBe('31');
    });

    it("scrolls the story's list to the top, and leaves the app bar it covers to the list beneath", () => {
      const fixture = boot();
      openStory(fixture);
      const story = storyLayer(fixture).list()!;
      const covered = fixture.debugElement.query(By.directive(EntryListComponent))
        .componentInstance as EntryListComponent;
      const toTop = jest.spyOn(story, 'scrollToTop').mockImplementation();
      const coveredToTop = jest.spyOn(covered, 'scrollToTop').mockImplementation();

      story.scrolling.onScroll(900);
      story.scrolling.onScroll(1200);
      fixture.detectChanges();
      fixture.componentInstance.onScrollListTop();

      expect(fixture.componentInstance.headerHidden()).toBe(covered.collapsed());
      expect(toTop).toHaveBeenCalled();
      expect(coveredToTop).not.toHaveBeenCalled();
    });

    it("focuses the story's own show-sidebar button when the sidebar hides", () => {
      const fixture = boot();
      openStory(fixture);

      TestBed.inject(SidebarVisibilityService).hide();
      fixture.detectChanges();

      expect(document.activeElement?.closest('app-story-layer')).not.toBeNull();
      expect(document.activeElement?.getAttribute('aria-label')).toBe('Show sidebar');
    });

    it('opens as a layer over the list, which stays mounted and is not asked for again', () => {
      const fixture = boot();
      const list = element(fixture).querySelector('section.list app-entry-list');

      openStory(fixture);

      expect(element(fixture).querySelector('.story-overlay app-story-layer')).not.toBeNull();
      expect(element(fixture).querySelector('section.list app-entry-list')).toBe(list);
      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
    });

    it('leaves the list alone once the story closes', () => {
      const fixture = boot();
      openStory(fixture);

      pp.next(convertToParamMap({}));
      fixture.detectChanges();

      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
    });
  });
});
