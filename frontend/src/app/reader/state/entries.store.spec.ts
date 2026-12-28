import {
  EnvironmentInjector,
  WritableSignal,
  createEnvironmentInjector,
  runInInjectionContext,
  signal,
} from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { transientGatewayRetryInterceptor } from '../../core/http/retry-transient-gateway-errors';
import { TokenStore } from '../../core/auth/token.store';
import { EntriesStore } from './entries.store';
import { EntryBodyService } from '../article/content/entry-body.service';
import { EntryRowCache } from './entry-row-cache';
import { EntrySocialActs } from './entry-social-acts';
import { pickEntryState } from './entry-state';
import { LandedList } from './landed-list';
import { EntryDetailDto, EntryDto } from '../models';
import { VoteValue } from '../vote-pill/vote';
import { CompletedEntryDto } from './completed-entry';
import { markTerms } from '../../shared/marked-text/search-marks';
import {
  aLinkCard,
  anEntry,
  anEntryState,
  aStory,
  aStoryArticle,
} from '../../../testing/entry-testing';
import { TrendingStoryDto } from '../trending/trending.models';
import { storyOf } from './list-item';
import { listPageOf } from './list-page';
import { aThreadPost } from '../../../testing/thread-testing';
import { ConnectivityService } from '../../offline/connectivity.service';
import { OfflineReading } from '../../offline/reading/offline-reading.service';
import { ListPage } from './list-page';

const entry = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    id,
    ...over,
  });

const completed = (id: number, over: Partial<CompletedEntryDto> = {}): CompletedEntryDto => ({
  id,
  pending: false,
  summary: null,
  excerpt: '',
  imageUrl: null,
  imageWidth: null,
  imageHeight: null,
  imageRenditions: [],
  media: [],
  linkCards: [],
  thread: [],
  threadLength: 1,
  share: null,
  quote: null,
  ...over,
});

describe('EntriesStore', () => {
  let store: EntriesStore;
  let rows: EntryRowCache;
  let socialActs: EntrySocialActs;
  let ctrl: HttpTestingController;
  let tokens: TokenStore;
  let offline: WritableSignal<boolean>;
  let buildKeptPage: jest.Mock<Promise<ListPage | null>>;
  beforeEach(() => {
    localStorage.clear();
    offline = signal(false);
    buildKeptPage = jest.fn().mockResolvedValue(null);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([transientGatewayRetryInterceptor])),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: ConnectivityService, useValue: { offline, unreachable: signal(false) } },
        { provide: OfflineReading, useValue: { buildKeptPage } },
      ],
    });
    tokens = TestBed.inject(TokenStore);
    tokens.set('account-a.jwt');
    store = TestBed.inject(EntriesStore);
    rows = TestBed.inject(EntryRowCache);
    socialActs = TestBed.inject(EntrySocialActs);
    ctrl = TestBed.inject(HttpTestingController);
  });

  /** Answers every state call on the wire with the state `entries` carry (#2779). */
  const answerStates = (...entries: EntryDto[]): void => {
    ctrl
      .match('https://api.test/api/entries/state')
      .forEach((request) => request.flush({ states: entries.map(pickEntryState) }));
  };

  describe('beside another list on screen (#2329)', () => {
    const ENTRIES_URL = 'https://api.test/api/entries';
    const STORY_URL = 'https://api.test/api/entries/trending-stories/42';
    let other: EntriesStore;
    let otherHost: EnvironmentInjector;

    beforeEach(() => {
      otherHost = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
      other = runInInjectionContext(otherHost, () => new EntriesStore());
    });

    function land(list: EntriesStore, entries: EntryDto[]): void {
      list.load({ view: 'all' });
      ctrl.expectOne((request) => request.url === ENTRIES_URL).flush({ entries, nextCursor: null });
    }

    function landStory(list: EntriesStore, entries: EntryDto[]): void {
      list.load({ view: 'all', storyId: 42 });
      ctrl
        .expectOne((request) => request.url === STORY_URL)
        .flush({
          entries,
          nextCursor: null,
          title: null,
          memberCount: entries.length,
          unreadCount: entries.length,
          lastOpenedAt: null,
          newEntryIds: [],
        });
    }

    it('shows a change made in either list in the other that holds the same row', () => {
      land(store, [entry(7), entry(9)]);
      landStory(other, [entry(7)]);

      other.setState(7, { isFavorite: true });
      store.setState(7, { isViewed: true });

      for (const list of [store, other]) {
        expect(list.entry(7)).toMatchObject({ isFavorite: true, isViewed: true, isHidden: true });
      }
      expect(store.entries().map((row) => row.id)).toEqual([7, 9]);
      ctrl
        .match('https://api.test/api/entries/7/state')
        .forEach((call) => call.flush({ state: {} }));
    });

    it('shows a row read in both lists once one marks it read without a request', () => {
      land(store, [entry(7, { isHidden: false })]);
      landStory(other, [entry(7, { isHidden: false })]);

      rows.markHiddenLocally([7]);

      expect(store.entry(7)?.isHidden).toBe(true);
      expect(other.entry(7)?.isHidden).toBe(true);
    });

    it("marks a story's rows read where the list underneath shares them, and leaves the rest of it unread", () => {
      land(store, [entry(7, { isHidden: false }), entry(9, { isHidden: false })]);
      landStory(other, [entry(7, { isHidden: false })]);

      rows.markHiddenLocally(other.entries().map((row) => row.id));
      expect(store.entry(9)?.isHidden).toBe(false);
      land(store, [entry(7, { isHidden: true }), entry(9, { isHidden: false })]);

      expect(other.entry(7)?.isHidden).toBe(true);
      expect(store.entry(7)?.isHidden).toBe(true);
      expect(store.entry(9)?.isHidden).toBe(false);
    });

    it('shows a completed row completed in both lists', () => {
      land(store, [entry(7, { pending: true })]);
      landStory(other, [entry(7, { pending: true })]);

      rows.mergeCompleted([completed(7, { summary: 'Filled in' })]);

      expect(store.entry(7)).toMatchObject({ pending: false, summary: 'Filled in' });
      expect(other.entry(7)).toMatchObject({ pending: false, summary: 'Filled in' });
    });

    it('rolls a failed change back in both lists, and shows the failure on the banner of the list that made it', () => {
      land(store, [entry(7, { isKept: false })]);
      landStory(other, [entry(7, { isKept: false })]);

      other.setState(7, { isKept: true });
      expect(store.entry(7)?.isKept).toBe(true);
      ctrl
        .expectOne('https://api.test/api/entries/7/state')
        .flush({ title: 'err' }, { status: 500, statusText: 'err' });

      expect(store.entry(7)?.isKept).toBe(false);
      expect(other.entry(7)?.isKept).toBe(false);
      expect(other.error()).not.toBeNull();
      expect(store.error()).toBeNull();
    });

    it("keeps a change on the wire in one list across the other list's reload", () => {
      land(store, [entry(7, { isFavorite: false })]);
      landStory(other, [entry(7, { isFavorite: false })]);
      other.setState(7, { isFavorite: true });

      land(store, [entry(7, { isFavorite: false })]);

      expect(store.entry(7)?.isFavorite).toBe(true);
      expect(other.entry(7)?.isFavorite).toBe(true);
      ctrl.expectOne('https://api.test/api/entries/7/state').flush({ state: {} });
    });

    it("shows a story's article changed in the story's list on the Trending card", () => {
      const share = entry(3);
      store.load({ view: 'trending', window: 'day' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/trending')
        .flush({
          window: 'day',
          builtAt: null,
          stories: [aStory({ articles: [aStoryArticle({ id: 7, shares: [share] })] })],
        });
      landStory(other, [entry(7), entry(3)]);

      other.setState(7, { isViewed: true });
      rows.markSharedLocally(3);

      const article = storyOf(store.items()[0])?.articles[0];
      expect(article?.isViewed).toBe(true);
      expect(article?.shares[0]).toBe(share);
      ctrl.expectOne('https://api.test/api/entries/7/state').flush({ state: {} });
    });

    it("keeps what only a list sends with a row, its copies' grouping included, when the other list reloads it", () => {
      landStory(other, [
        entry(7, {
          joinedAt: '2026-11-18T10:00:00+00:00',
          effectiveAt: '2026-11-18T09:00:00+00:00',
          duplicates: [entry(8)],
        }),
      ]);

      land(store, [entry(7, { title: 'Newer' })]);
      rows.markHiddenLocally([8]);

      expect(other.entry(7)).toMatchObject({
        title: 'Newer',
        joinedAt: '2026-11-18T10:00:00+00:00',
        effectiveAt: '2026-11-18T09:00:00+00:00',
        duplicates: [expect.objectContaining({ id: 8, isHidden: true })],
      });
      expect(store.entry(7)?.joinedAt).toBeUndefined();
      expect(store.entry(7)?.effectiveAt).toBeUndefined();
      expect(store.entry(7)?.duplicates).toBeUndefined();
    });

    it('drops a row once neither list holds it, and keeps one a list still holds', () => {
      land(store, [entry(7), entry(9)]);
      landStory(other, [entry(7), entry(8)]);

      land(store, [entry(9)]);
      expect(rows.entry(7)).not.toBeNull();
      otherHost.destroy();

      expect(rows.entry(7)).toBeNull();
      expect(rows.entry(8)).toBeNull();
      expect(rows.entry(9)).not.toBeNull();
    });
  });

  it('fetches state for a landed page and for an appended page (#2779)', () => {
    const stateUrl = 'https://api.test/api/entries/state';
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1, { duplicates: [entry(2)] })], nextCursor: 'C1' });

    const first = ctrl.expectOne(stateUrl);
    expect(first.request.method).toBe('POST');
    expect(first.request.body).toEqual({ ids: [1, 2] });
    first.flush({ states: [anEntryState({ id: 2, isFavorite: true })] });
    expect(rows.entry(2)).toEqual(expect.objectContaining({ isFavorite: true, stateLoaded: true }));

    store.loadMore();
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(3)], nextCursor: null });

    expect(ctrl.expectOne(stateUrl).request.body).toEqual({ ids: [3] });
  });

  it('a reload asks again for a loaded row, which stays loaded and takes the fresh count (#2779)', () => {
    const stateUrl = 'https://api.test/api/entries/state';
    const landPage = () =>
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: null });
    store.load({ view: 'all' });
    landPage();
    ctrl.expectOne(stateUrl).flush({ states: [anEntryState({ id: 1, likeCount: 3 })] });

    store.reload();
    landPage();

    expect(store.entries()[0]).toEqual(
      expect.objectContaining({ likeCount: 3, stateLoaded: true }),
    );
    ctrl.expectOne(stateUrl).flush({ states: [anEntryState({ id: 1, likeCount: 5 })] });
    expect(store.entries()[0]).toEqual(
      expect.objectContaining({ likeCount: 5, stateLoaded: true }),
    );
  });

  it('keeps a favourite that settled while the opened article was still loading (#2779)', async () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });
    answerStates(entry(1));
    TestBed.inject(EntryBodyService).body(1);
    await Promise.resolve();

    store.setState(1, { isFavorite: true });
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({ state: {} });
    ctrl.expectOne('https://api.test/api/entries/1').flush({
      entry: { ...entry(1, { isFavorite: false }), contentHtml: '' },
      completed: { id: 1 },
    });

    expect(store.entries()[0].isFavorite).toBe(true);
  });

  it('loads a first page and records a next cursor', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1]);
    expect(store.nextCursor()).toBe('C1');
    expect(store.loadedAt()).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);
  });

  it('reloads the list it last loaded', () => {
    store.load({ view: 'all', subscription: 7 });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1), entry(2)], nextCursor: null });

    store.reload();

    const again = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(again.request.params.get('view')).toBe('all');
    again.flush({ entries: [entry(2)], nextCursor: null });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([2]);
  });

  it('drops a load in flight when the selection has no entry list', () => {
    store.load({ view: 'all' });
    const first = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');

    store.load(null);

    expect(first.cancelled).toBe(true);
    expect(store.loading()).toBe(false);
    expect(store.nextCursor()).toBeNull();
    store.reload();
    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
  });

  it('reloads nothing before any list was loaded', () => {
    store.reload();

    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
  });

  it('reloads the Trending list when Trending is the list it shows', () => {
    store.load({ view: 'trending', window: 'day' });
    ctrl
      .expectOne('https://api.test/api/trending?window=day')
      .flush({ window: 'day', builtAt: null, stories: [aStory()] });

    store.reloadIfShowing('trending');

    ctrl.expectOne('https://api.test/api/trending?window=day');
  });

  it('leaves any other list alone when asked to reload Trending', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    store.reloadIfShowing('trending');

    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
  });

  it('reloads the Your stream list when Your stream is the list it shows', () => {
    store.load({ view: 'your-stream' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries/your-stream')
      .flush({ entries: [entry(1)], nextCursor: null });

    store.reloadIfShowing('yourStream');

    ctrl.expectOne((request) => request.url === 'https://api.test/api/entries/your-stream');
  });

  it('leaves any other list alone when asked to reload Your stream', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    store.reloadIfShowing('yourStream');

    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries/your-stream');
  });

  it('keeps the previous entries visible while a reload is on the wire', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });

    store.load({ view: 'all' });
    expect(store.loading()).toBe(true);
    // The stale list stays on screen instead of a blank pane (#254); the next
    // cursor is dropped so no pagination can extend the outgoing list.
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1]);
    expect(store.nextCursor()).toBeNull();

    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(2)], nextCursor: null });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([2]);
  });

  it('drops the retained entries when the reload fails', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });

    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ title: 'nope' }, { status: 500, statusText: 'Server Error' });

    // Loading is over, so the rows would un-dim and become interactive again —
    // showing the previous view's entries under an error banner (#254).
    expect(store.entries()).toEqual([]);
    expect(store.error()).not.toBeNull();
  });

  describe('Kept from the offline library (#2830)', () => {
    const ENTRIES_URL = 'https://api.test/api/entries';
    const STATE_URL = 'https://api.test/api/entries/state';
    const LABEL = { id: 7, name: 'Later', color: null, icon: null };
    const stored = [
      entry(4, { isKept: true, labels: [LABEL], stateLoaded: true }),
      entry(5, { isKept: true, labels: [], stateLoaded: true }),
    ];
    const settle = () => new Promise((resolve) => setTimeout(resolve));
    const failOffline = () =>
      ctrl
        .expectOne((request) => request.url === ENTRIES_URL)
        .error(new ProgressEvent('error'), { status: 0 });

    beforeEach(() => buildKeptPage.mockResolvedValue({ items: stored, nextCursor: null }));

    it('falls back to the library on a status-0 failure before offline mode', async () => {
      store.load({ view: 'kept', label: 7 });
      failOffline();
      await settle();

      expect(buildKeptPage).toHaveBeenCalledWith({ view: 'kept', label: 7 });
      expect(store.entries()).toEqual([
        expect.objectContaining({ id: 4, isKept: true, labels: [LABEL], stateLoaded: true }),
        expect.objectContaining({ id: 5, isKept: true, labels: [], stateLoaded: true }),
      ]);
      expect(store.loading()).toBe(false);
      expect(store.error()).toBeNull();
      expect(store.nextCursor()).toBeNull();
      ctrl.expectNone(STATE_URL);
    });

    it('serves Kept from the library without a request while offline', async () => {
      offline.set(true);
      store.load({ view: 'kept' });
      ctrl.expectNone((request) => request.url === ENTRIES_URL);
      await settle();

      expect(store.entries().map((listed) => listed.id)).toEqual([4, 5]);
      expect(rows.entry(4)).toEqual(expect.objectContaining({ isKept: true, labels: [LABEL] }));
      ctrl.expectNone(STATE_URL);
    });

    it('asks the server when the library holds nothing, offline or not', async () => {
      buildKeptPage.mockResolvedValue(null);
      offline.set(true);
      store.load({ view: 'kept' });
      await settle();

      failOffline();
      await settle();
      expect(store.entries()).toEqual([]);
      expect(store.error()).not.toBeNull();
    });

    it('lets a newer load supersede a library read still pending', async () => {
      offline.set(true);
      store.load({ view: 'kept' });
      offline.set(false);
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === ENTRIES_URL)
        .flush({ entries: [entry(1)], nextCursor: null });
      await settle();

      expect(store.entries().map((listed) => listed.id)).toEqual([1]);
    });

    it('leaves the library alone when an online Kept load succeeds', async () => {
      store.load({ view: 'kept' });
      ctrl
        .expectOne((request) => request.url === ENTRIES_URL)
        .flush({ entries: [entry(1)], nextCursor: null });
      await settle();

      expect(buildKeptPage).not.toHaveBeenCalled();
      expect(store.entries().map((listed) => listed.id)).toEqual([1]);
    });

    it('keeps the rows already shown when another view fails with status 0', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === ENTRIES_URL)
        .flush({ entries: [entry(1)], nextCursor: 'C1' });

      store.load({ view: 'unread' });
      failOffline();

      expect(store.entries().map((listed) => listed.id)).toEqual([1]);
      expect(store.error()).not.toBeNull();
      expect(buildKeptPage).not.toHaveBeenCalled();
    });
  });

  it('a first page sets the list debug and a later page leaves it', () => {
    const debugHeaders = (source: string, app: number) => ({
      headers: { 'X-List-Source': source, 'Server-Timing': `app;dur=${app}` },
    });
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' }, debugHeaders('database-cached', 9));
    expect(store.listDebug()).toMatchObject({ source: 'database-cached', serverMs: 9 });

    store.loadMore();
    ctrl
      .expectOne((request) => request.params.get('cursor') === 'C1')
      .flush({ entries: [entry(2)], nextCursor: null }, debugHeaders('cache', 2));
    expect(store.listDebug()).toMatchObject({ source: 'database-cached', serverMs: 9 });

    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ title: 'nope' }, { status: 500, statusText: 'Server Error' });
    expect(store.listDebug()).toBeNull();
  });

  it('forgets the list debug when the selection has no entry list', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null }, { headers: { 'X-List-Source': 'cache' } });

    store.load(null);

    expect(store.listDebug()).toBeNull();
  });

  describe('posts put above the list (#3300)', () => {
    const READ_AT = '2026-12-27T14:00:00Z';
    const listedIds = () => store.entries().map((listedEntry) => listedEntry.id);
    const batches = () => store.arrivedBatches().map((batch) => [...batch]);

    function loadList(...ids: number[]): void {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: ids.map((id) => entry(id)), nextCursor: 'C1' });
    }

    beforeEach(() => loadList(2, 1));

    it('stand above it, with no list request and the same place to page on from', () => {
      store.prepend([entry(4), entry(3)], READ_AT);

      expect(listedIds()).toEqual([4, 3, 2, 1]);
      expect(store.nextCursor()).toBe('C1');
      expect(store.loading()).toBe(false);
      ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
    });

    it('come in batches, the latest first', () => {
      store.prepend([entry(4), entry(3)], READ_AT);
      store.prepend([entry(5)], READ_AT);

      expect(listedIds()).toEqual([5, 4, 3, 2, 1]);
      expect(batches()).toEqual([[5], [4, 3]]);
    });

    it('are what the list is as fresh as', () => {
      store.prepend([entry(3)], READ_AT);

      expect(store.loadedAt()).toBe(READ_AT);
    });

    it('take the place of a row that shows one of their entries', () => {
      store.prepend([entry(3, { duplicates: [entry(2)] })], READ_AT);

      expect(listedIds()).toEqual([3, 1]);
    });

    it('are not listed a second time by a later page that holds them', () => {
      store.prepend([entry(9)], READ_AT);
      store.loadMore();
      ctrl
        .expectOne((request) => request.params.get('cursor') === 'C1')
        .flush({ entries: [entry(9), entry(0)], nextCursor: null });

      expect(listedIds()).toEqual([9, 2, 1, 0]);
    });

    it('ask for their own state', () => {
      ctrl.match((request) => request.url === 'https://api.test/api/entries/state');

      store.prepend([entry(3, { stateLoaded: false })], READ_AT);

      const asked = ctrl.match((request) => request.url === 'https://api.test/api/entries/state');
      expect(asked.map(({ request }) => request.body)).toEqual([{ ids: [3] }]);
    });

    it('are part of the list like any other once it loads anew', () => {
      store.prepend([entry(3)], READ_AT);
      loadList(3, 2, 1);

      expect(batches()).toEqual([]);
    });
  });

  describe('a first page read elsewhere, put in place of the list (#3328)', () => {
    const READ_AT = '2026-12-28T14:00:00Z';
    const listUrl = 'https://api.test/api/entries';
    const listedIds = () => store.entries().map((listedEntry) => listedEntry.id);

    beforeEach(() => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === listUrl)
        .flush({ entries: [entry(2), entry(1)], nextCursor: 'C1' });
    });

    it('is the list from then on, with no list request', () => {
      store.prepend([entry(3)], READ_AT);
      const landings = store.landings();
      store.replaceWith({ items: [entry(9), entry(8)], nextCursor: 'C2' }, READ_AT);

      expect(listedIds()).toEqual([9, 8]);
      expect(store.arrivedBatches()).toEqual([]);
      expect(store.landings()).toBe(landings + 1);
      expect(store.nextCursor()).toBe('C2');
      expect(store.loadedAt()).toBe(READ_AT);
      expect(store.loading()).toBe(false);
      ctrl.expectNone((request) => request.url === listUrl);
    });

    it('puts all its arrived rows on top, as the only batch (#3334)', () => {
      store.prepend([entry(3)], READ_AT);
      const page = { items: [entry(2), entry(9), entry(1), entry(8)], nextCursor: null };

      store.replaceWith(page, READ_AT, [entry(9), entry(8)]);

      expect(listedIds()).toEqual([9, 8, 2, 1]);
      expect(store.arrivedBatches()).toEqual([new Set([9, 8])]);
    });

    it('drops a later page of the old list still on the wire', () => {
      store.loadMore();
      const laterPage = ctrl.expectOne((request) => request.params.get('cursor') === 'C1');

      store.replaceWith({ items: [entry(9)], nextCursor: 'C2' }, READ_AT);

      expect(laterPage.cancelled).toBe(true);
      expect(store.loadingMore()).toBe(false);
    });

    it('asks for the state of its rows again', () => {
      const stateUrl = 'https://api.test/api/entries/state';
      ctrl.match((request) => request.url === stateUrl);

      store.replaceWith({ items: [entry(9), entry(8)], nextCursor: null }, READ_AT);

      const asked = ctrl.match((request) => request.url === stateUrl);
      expect(asked.map(({ request }) => request.body)).toEqual([{ ids: [9, 8] }]);
    });
  });

  it('appends on loadMore and terminates on a null cursor', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });
    store.loadMore();
    ctrl
      .expectOne((request) => request.params.get('cursor') === 'C1')
      .flush({ entries: [entry(2)], nextCursor: null });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1, 2]);
    store.loadMore();
    // no cursor -> no request
    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');
  });

  it('pages on past pages that hold no entries but a cursor (#3283)', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: 'C1' });
    store.loadMore();
    ctrl
      .expectOne((request) => request.params.get('cursor') === 'C1')
      .flush({ entries: [], nextCursor: 'C2' });
    store.loadMore();
    ctrl
      .expectOne((request) => request.params.get('cursor') === 'C2')
      .flush({ entries: [entry(1)], nextCursor: null });

    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1]);
    expect(store.nextCursor()).toBeNull();
  });

  // #91: a viewport-scaled prefetch margin fires the sentinel much earlier and
  // can re-fire while a page is still on the wire. Only one request may be in
  // flight, or a slow backend gets a burst and the same page is appended twice.
  it('ignores loadMore while a page is already in flight', () => {
    store.load({ view: 'unread' });
    const first = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');

    store.loadMore(); // still on the first page -> no cursor yet
    ctrl.expectNone((request) => request.params.get('cursor') === 'C1');
    first.flush({ entries: [entry(1)], nextCursor: 'C1' });

    store.loadMore();
    const more = ctrl.expectOne((request) => request.params.get('cursor') === 'C1');
    store.loadMore();
    store.loadMore();
    ctrl.expectNone((request) => request.url === 'https://api.test/api/entries');

    more.flush({ entries: [entry(2)], nextCursor: 'C2' });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1, 2]);
    expect(store.loadingMore()).toBe(false);
  });

  it('sends the changed query and replaces the list with its response', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.params.get('view') === 'all')
      .flush({ entries: [entry(9)], nextCursor: null });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([9]);
  });

  // #158: a refresh fires several overlapping load()s — the shell reloads on
  // every refresh slice AND again in the run's onDone. On a slow server (Strato)
  // their responses can arrive out of order. The store must apply only the
  // newest load's result; an older, partial reload that lands late must not
  // clobber the freshly-fetched items back off the list.
  it('cancels a superseded load so its response can never land after a newer one', () => {
    store.load({ view: 'unread' }); // an earlier reload (e.g. a partial slice)
    store.load({ view: 'unread' }); // a newer reload supersedes it
    const reqs = ctrl.match((request) => request.url === 'https://api.test/api/entries');
    expect(reqs.length).toBe(2);

    // The newer request returns first, with the full, fresh set...
    reqs[1].flush({ entries: [entry(1), entry(2)], nextCursor: null });
    // ...and the older one can never land late with a stale, partial set.
    expect(reqs[0].cancelled).toBe(true);

    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1, 2]);
    expect(store.nextCursor()).toBeNull();
    expect(store.loading()).toBe(false);
  });

  // #158: the same race across the load/loadMore boundary — a fresh load()
  // (a refresh reload) started while a loadMore page is still on the wire must
  // win; the late page must not append stale entries onto the reloaded list.
  it('cancels an in-flight loadMore page once a fresh load supersedes it', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });

    store.loadMore(); // page 2 goes on the wire
    const more = ctrl.expectOne((request) => request.params.get('cursor') === 'C1');

    // A refresh reloads the list from the top before page 2 comes back.
    store.load({ view: 'unread' });
    ctrl
      .expectOne(
        (request) =>
          request.url === 'https://api.test/api/entries' && !request.params.get('cursor'),
      )
      .flush({ entries: [entry(3), entry(4)], nextCursor: null });

    // The stale page 2 can never land late and append itself.
    expect(more.cancelled).toBe(true);

    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([3, 4]);
    expect(store.nextCursor()).toBeNull();
    expect(store.loadingMore()).toBe(false);
  });

  // A reload landing while a row's state PATCH is still on the wire carries the
  // server's not-yet-updated copy. Replacing the list wholesale undid the optimistic
  // flag, so the star emptied until a second tap re-sent it.
  it('keeps an in-flight optimistic state across a list reload that lands first', () => {
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    store.setState(1, { isFavorite: true });
    const patch = ctrl.expectOne('https://api.test/api/entries/1/state'); // still on the wire
    expect(store.entries()[0].isFavorite).toBe(true);

    // A refresh reloads the list before the server has applied the PATCH.
    store.load({ view: 'unread' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null }); // isFavorite still false server-side

    expect(store.entries()[0].isFavorite).toBe(true); // must survive the reload

    patch.flush({ state: {} });
    expect(store.entries()[0].isFavorite).toBe(true);
  });

  it('optimistically sets state and rolls back on error', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    store.setState(1, { isFavorite: true });
    expect(store.entries()[0].isFavorite).toBe(true);
    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    expect(store.entries()[0].isFavorite).toBe(false); // rolled back
  });

  it('starts each attempt of a state change, its retry included (#2066)', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });
    const onStarted = jest.fn();

    store.setState(1, { isFavorite: true }, { onStarted });
    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    store.retry();

    expect(onStarted).toHaveBeenCalledTimes(2);
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({});
  });

  it('mirrors the unread-clears-viewed coupling locally without sending isViewed (#478)', () => {
    store.load({ view: 'viewed' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [{ ...entry(1), isHidden: true, isViewed: true }], nextCursor: null });

    store.setState(1, { isHidden: false });

    // Local: marking unread also clears "opened", so the row leaves the view.
    expect(store.entries()[0].isHidden).toBe(false);
    expect(store.entries()[0].isViewed).toBe(false);
    // On the wire: only isHidden — the API rejects isViewed=false (it is one-way in).
    const testRequest = ctrl.expectOne('https://api.test/api/entries/1/state');
    expect(testRequest.request.body).toEqual({ isHidden: false });
    testRequest.flush({ state: {} });
  });

  it('reverts only the target entry on error, preserving an appended page', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: 'C1' });
    store.loadMore();
    ctrl
      .expectOne((request) => request.params.get('cursor') === 'C1')
      .flush({ entries: [entry(2)], nextCursor: null });
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1, 2]);

    store.setState(2, { isFavorite: true });
    expect(store.entries()[1].isFavorite).toBe(true);
    ctrl
      .expectOne('https://api.test/api/entries/2/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

    // The appended page survived the rollback; only entry 2 reverted.
    expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1, 2]);
    expect(store.entries()[1].isFavorite).toBe(false);
  });

  it('sets the error signal when a state PATCH fails', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    store.setState(1, { isFavorite: true });
    expect(store.error()).toBeNull(); // cleared at the start of the optimistic update
    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    expect(store.error()).not.toBeNull();
  });

  it('reverts a quiet state PATCH that fails without surfacing an error', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });
    const onFailed = jest.fn();

    store.setStateQuietly(1, { isShared: true }, { onFailed });
    expect(store.entries()[0].isShared).toBe(true);
    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

    expect(store.entries()[0].isShared).toBe(false);
    expect(store.error()).toBeNull();
    expect(onFailed).toHaveBeenCalledTimes(1);
  });

  // #432: the client marks the words Meilisearch actually matched, not only
  // the literal term typed. `matchedWords` is a page-level field, present
  // only on a search response, and empty whenever the database LIKE
  // fallback answered instead of the engine.
  describe('matchedWords (#432)', () => {
    it('exposes the words a search response carries', () => {
      store.load({ view: 'all', q: 'recieve' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry(1)], nextCursor: null, matchedWords: ['receive'] });
      expect(store.matchedWords()).toEqual(['receive']);
    });

    it('exposes none for a response carrying no matchedWords key', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: null });
      expect(store.matchedWords()).toEqual([]);
    });

    // Fix round 1: the brief originally said "replace on every response",
    // which also erased the words a still-on-screen page-1 row genuinely
    // matched. `loadMore` must UNION into the existing words instead — the
    // result set only grows, so the marks may only grow with it.
    it('unions matched words on loadMore instead of replacing them', () => {
      store.load({ view: 'all', q: 'recieve' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry(1)], nextCursor: 'C1', matchedWords: ['receive'] });
      expect(store.matchedWords()).toEqual(['receive']);

      store.loadMore();
      ctrl
        .expectOne((request) => request.params.get('cursor') === 'C1')
        .flush({ entries: [entry(2)], nextCursor: null, matchedWords: ['received'] });
      // Both words survive: page 1's row is still on screen and still
      // matched "receive"; page 2's row matched "received".
      expect(store.matchedWords()).toEqual(['receive', 'received']);
    });

    it('unions without duplicating a word both pages carried, keeping the casing first seen', () => {
      store.load({ view: 'all', q: 'recieve' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry(1)], nextCursor: 'C1', matchedWords: ['receive', 'Received'] });

      store.loadMore();
      ctrl
        .expectOne((request) => request.params.get('cursor') === 'C1')
        // 'RECEIVE' duplicates 'receive' case-insensitively; 'recieve' is new.
        .flush({ entries: [entry(2)], nextCursor: null, matchedWords: ['RECEIVE', 'recieve'] });

      expect(store.matchedWords()).toEqual(['receive', 'Received', 'recieve']);
    });

    // The regression this fix round exists to prevent: a row that arrived on
    // page 1 must keep marking the word IT matched even once page 2 lands
    // carrying a different word. Proven through the real `markTerms` — the
    // exact function `entry-row` renders through — rather than only
    // inspecting the store's array, so this pins the rendered outcome, not
    // an implementation detail.
    it('keeps marking a first-page row’s own match after loadMore brings different words', () => {
      store.load({ view: 'all', q: 'recieve received' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({
          entries: [entry(1, { title: 'Please receive this parcel' })],
          nextCursor: 'C1',
          matchedWords: ['receive'],
        });

      store.loadMore();
      ctrl
        .expectOne((request) => request.params.get('cursor') === 'C1')
        .flush({
          entries: [entry(2, { title: 'We received it yesterday' })],
          nextCursor: null,
          matchedWords: ['received'],
        });

      const page1Segments = markTerms('Please receive this parcel', store.matchedWords());
      expect(
        page1Segments.some((segment) => segment.marked && segment.text.toLowerCase() === 'receive'),
      ).toBe(true);
    });

    // The test that actually catches leakage: words from one query must never
    // survive into a later query that carries none of its own — a stale word
    // would mark text in results that never matched it, which is worse than
    // marking nothing (#432).
    it('clears matched words once a later query carries none of its own', () => {
      store.load({ view: 'all', q: 'recieve' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry(1)], nextCursor: null, matchedWords: ['receive'] });
      expect(store.matchedWords()).toEqual(['receive']);

      // Leaving search for the plain list — a response with no matchedWords key.
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(2)], nextCursor: null });
      expect(store.matchedWords()).toEqual([]);
    });

    it('clears matched words once a different search carries none of its own', () => {
      store.load({ view: 'all', q: 'recieve' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry(1)], nextCursor: null, matchedWords: ['receive'] });

      // A second search whose engine (or fallback) matched nothing beyond the
      // literal term — an empty array is a valid, non-error answer.
      store.load({ view: 'all', q: 'punk' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries/search')
        .flush({ entries: [entry(3)], nextCursor: null, matchedWords: [] });
      expect(store.matchedWords()).toEqual([]);
    });
  });

  it('marks the given entries hidden in place without an HTTP call', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1), entry(2), entry(3)], nextCursor: null });
    answerStates(entry(1), entry(2), entry(3));

    rows.markHiddenLocally([1, 3]);

    const byId = new Map(
      store.entries().map((listedEntry) => [listedEntry.id, listedEntry.isHidden]),
    );
    expect(byId.get(1)).toBe(true);
    expect(byId.get(2)).toBe(false);
    expect(byId.get(3)).toBe(true);
    ctrl.expectNone(() => true);
  });

  it('marks an entry shared in place without an HTTP call', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1), entry(2)], nextCursor: null });
    answerStates(entry(1), entry(2));

    rows.markSharedLocally(2);

    expect(store.entries().map((listedEntry) => listedEntry.isShared)).toEqual([false, true]);
    ctrl.expectNone(() => true);
  });

  describe('merging completed rows (#1502)', () => {
    const card = aLinkCard({ url: 'https://news.test/', title: 'Story' });

    beforeEach(() => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({
          entries: [
            entry(1, { pending: true, duplicates: [entry(9)], recommendationReason: 'Because' }),
            entry(2, { pending: true }),
          ],
          nextCursor: null,
        });
    });

    it('takes the self-reply thread a completion folded into the row', () => {
      const reply = aThreadPost({ text: 'Part two' });

      rows.mergeCompleted([completed(1, { thread: [reply] })]);

      expect(store.entries()[0].thread).toEqual([reply]);
    });

    it('takes everything completion filled in, keeping what only the list knows', () => {
      rows.mergeCompleted([
        completed(1, { linkCards: [card], pending: false, excerpt: 'Filled', share: 'media' }),
        completed(7),
      ]);

      const [first, second] = store.entries();
      expect(first.pending).toBe(false);
      expect(first.linkCards).toEqual([card]);
      expect(first.excerpt).toBe('Filled');
      expect(first.share).toBe('media');
      expect(first.duplicates!.map((duplicate) => duplicate.id)).toEqual([9]);
      expect(first.recommendationReason).toBe('Because');
      expect(second.pending).toBe(true);
      expect(store.entries().map((listed) => listed.id)).toEqual([1, 2]);
    });

    it('keeps the list and its rows as they are when a round fills nothing in', () => {
      const before = store.entries();

      rows.mergeCompleted([completed(1, { pending: true }), completed(2, { pending: true })]);

      expect(store.entries()).toBe(before);
    });

    it('replaces only the rows a round filled in', () => {
      const [first] = store.entries();

      rows.mergeCompleted([completed(1, { pending: true }), completed(2, { pending: false })]);

      expect(store.entries()[0]).toBe(first);
      expect(store.entries()[1].pending).toBe(false);
    });

    it('keeps what a round filled in when a state change on the wire fails', () => {
      store.setState(2, { isFavorite: true });
      const patch = ctrl.expectOne('https://api.test/api/entries/2/state');
      rows.mergeCompleted([completed(2, { linkCards: [card], pending: false })]);

      patch.flush('nope', { status: 500, statusText: 'Server Error' });

      expect(store.entries()[1]).toMatchObject({
        isFavorite: false,
        pending: false,
        linkCards: [card],
      });
    });

    it('keeps a completed card when a stale answer still says pending', () => {
      rows.mergeCompleted([completed(2, { linkCards: [card], pending: false })]);

      rows.mergeCompleted([completed(2, { pending: true })]);

      expect(store.entries()[1]).toMatchObject({ pending: false, linkCards: [card] });
    });

    it('keeps a post completed without cards when a stale answer still says pending', () => {
      rows.mergeCompleted([completed(2, { pending: false, excerpt: 'Filled' })]);

      rows.mergeCompleted([completed(2, { pending: true, excerpt: 'Stale' })]);

      expect(store.entries()[1]).toMatchObject({ pending: false, excerpt: 'Filled' });
    });
  });

  describe('an entry the list does not hold (#1553)', () => {
    const card = aLinkCard({ url: 'https://news.test/', title: 'Story' });
    const failure = { type: 'x', title: 't', status: 500 };

    beforeEach(() => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: null });
      store.holdUnlisted(entry(9, { pending: true }), rows.detailStateAdopter(9));
    });

    it('finds it by id without showing it in the list', () => {
      expect(store.entry(9)?.id).toBe(9);
      expect(store.entries().map((listed) => listed.id)).toEqual([1]);
    });

    it('keeps the body of a detail copy out of the row it holds', () => {
      store.holdUnlisted(
        {
          ...entry(9),
          contentHtml: '<p>Body</p>',
          chapters: null,
          transcript: null,
        } as EntryDetailDto,
        rows.detailStateAdopter(9),
      );

      expect(store.entry(9)).not.toHaveProperty('contentHtml');
      expect(rows.entry(9)).not.toHaveProperty('contentHtml');
    });

    it('prefers the listed row once the list holds the same entry', () => {
      store.holdUnlisted(entry(1, { title: 'Held copy' }), rows.detailStateAdopter(1));

      expect(store.entry(1)).toBe(store.entries()[0]);
    });

    it('keeps its cards when a state change on the wire fails after a completion', () => {
      store.setState(9, { isFavorite: true });
      const patch = ctrl.expectOne('https://api.test/api/entries/9/state');
      rows.mergeCompleted([completed(9, { linkCards: [card] })]);

      patch.flush(failure, { status: 500, statusText: 'err' });

      expect(store.entry(9)).toMatchObject({
        isFavorite: false,
        pending: false,
        linkCards: [card],
      });
    });

    it('mirrors the viewed-hides coupling on a state change', () => {
      store.setState(9, { isViewed: true });

      expect(store.entry(9)).toMatchObject({ isViewed: true, isHidden: true });
      expect(ctrl.expectOne('https://api.test/api/entries/9/state').request.body).toEqual({
        isViewed: true,
      });
    });

    it('keeps an in-flight optimistic state when it is held again before the PATCH lands', () => {
      store.setState(9, { isFavorite: true });
      const patch = ctrl.expectOne('https://api.test/api/entries/9/state');

      store.holdUnlisted(entry(9), rows.detailStateAdopter(9));

      expect(store.entry(9)?.isFavorite).toBe(true);
      patch.flush({ state: {} });
    });

    it('keeps the held entry as it is when a round fills nothing in', () => {
      const before = store.entry(9);

      rows.mergeCompleted([completed(9, { pending: true })]);

      expect(store.entry(9)).toBe(before);
    });

    it('holds several unlisted entries, and drops those outside the kept ids', () => {
      store.holdUnlisted(entry(7), rows.detailStateAdopter(7));
      store.holdUnlisted(entry(8), rows.detailStateAdopter(8));

      store.releaseUnlistedExcept(new Set([7]));

      expect(store.entry(7)?.id).toBe(7);
      expect(store.entry(8)).toBeNull();
      expect(store.entry(9)).toBeNull();
    });

    it('keeps its unlisted entries when the list reloads', () => {
      store.holdUnlisted(entry(7), rows.detailStateAdopter(7));

      store.load({ view: 'unread' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(2)], nextCursor: null });

      expect(store.entry(7)?.id).toBe(7);
      expect(store.entry(9)?.id).toBe(9);
      expect(store.entries().map((listed) => listed.id)).toEqual([2]);
    });

    it('lets go of it on release and on an identity change', () => {
      store.releaseUnlisted();
      expect(store.entry(9)).toBeNull();

      store.holdUnlisted(entry(9), rows.detailStateAdopter(9));
      tokens.clear();
      TestBed.tick();
      expect(store.entry(9)).toBeNull();
    });
  });

  it('reports a failed state PATCH to onFailed only', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    const outcome = { onSaved: jest.fn(), onFailed: jest.fn() };
    store.setState(1, { isHidden: true }, outcome);
    expect(outcome.onFailed).not.toHaveBeenCalled();
    ctrl
      .expectOne('https://api.test/api/entries/1/state')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    expect(outcome.onFailed).toHaveBeenCalledTimes(1);
    expect(outcome.onSaved).not.toHaveBeenCalled();
  });

  it('reports a saved state PATCH to onSaved only', () => {
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [entry(1)], nextCursor: null });

    const outcome = { onSaved: jest.fn(), onFailed: jest.fn() };
    store.setState(1, { isHidden: true }, outcome);
    expect(outcome.onSaved).not.toHaveBeenCalled();
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({ state: { entryId: 1 } });
    expect(outcome.onSaved).toHaveBeenCalledTimes(1);
    expect(outcome.onFailed).not.toHaveBeenCalled();
  });

  // #996: the error surface offers a retry that replays exactly the operation
  // that failed — not a blanket reload — so a failed pagination or row action
  // resumes where it broke, and a dismiss clears the banner without a request.
  describe('retry and dismiss (#996)', () => {
    const flushError = (testRequest: TestRequest): void =>
      testRequest.flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

    it('retries a failed first-page load by re-issuing the same query', () => {
      store.load({ view: 'unread' });
      flushError(ctrl.expectOne((request) => request.params.get('view') === 'unread'));
      expect(store.error()).not.toBeNull();

      store.retry();
      expect(store.error()).toBeNull();
      ctrl
        .expectOne((request) => request.params.get('view') === 'unread')
        .flush({ entries: [entry(1)], nextCursor: null });
      expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1]);
    });

    it('retries a failed loadMore by re-requesting the same cursor', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: 'C1' });

      store.loadMore();
      flushError(ctrl.expectOne((request) => request.params.get('cursor') === 'C1'));
      expect(store.error()).not.toBeNull();

      store.retry();
      ctrl
        .expectOne((request) => request.params.get('cursor') === 'C1')
        .flush({ entries: [entry(2)], nextCursor: null });
      expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1, 2]);
      expect(store.error()).toBeNull();
    });

    it('retries a failed state PATCH by re-sending it', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: null });

      store.setState(1, { isFavorite: true });
      flushError(ctrl.expectOne('https://api.test/api/entries/1/state'));
      expect(store.entries()[0].isFavorite).toBe(false); // rolled back
      expect(store.error()).not.toBeNull();

      store.retry();
      expect(store.entries()[0].isFavorite).toBe(true); // optimistic re-applied
      ctrl.expectOne('https://api.test/api/entries/1/state').flush({ state: {} });
      expect(store.entries()[0].isFavorite).toBe(true);
      expect(store.error()).toBeNull();
    });

    it('does nothing when no operation has failed', () => {
      store.retry();
      ctrl.expectNone(() => true);
    });

    it('forgets the failed operation once a fresh load supersedes it', () => {
      store.load({ view: 'unread' });
      flushError(ctrl.expectOne((request) => request.url === 'https://api.test/api/entries'));

      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.params.get('view') === 'all')
        .flush({ entries: [entry(1)], nextCursor: null });
      answerStates(entry(1));

      store.retry();
      ctrl.expectNone(() => true); // the failed load is no longer pending a retry
    });

    it('dismisses the error and forgets the pending retry', () => {
      store.load({ view: 'unread' });
      flushError(ctrl.expectOne((request) => request.url === 'https://api.test/api/entries'));
      expect(store.error()).not.toBeNull();

      store.dismissError();
      expect(store.error()).toBeNull();

      store.retry();
      ctrl.expectNone(() => true);
    });
  });

  describe('transient gateway failures (#1420)', () => {
    const flushStatus = (testRequest: TestRequest, status: number): void =>
      testRequest.flush({ type: 'x', title: 't', status }, { status, statusText: 'err' });
    const listRequest =
      (view: string) => (request: { params: { get(name: string): string | null } }) =>
        request.params.get('view') === view;

    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    it('retries a 504 without showing the banner and lands the retried page', () => {
      store.load({ view: 'unread' });
      flushStatus(ctrl.expectOne(listRequest('unread')), 504);
      expect(store.error()).toBeNull();
      expect(store.loading()).toBe(true);

      jest.advanceTimersByTime(2000);
      ctrl.expectOne(listRequest('unread')).flush({ entries: [entry(1)], nextCursor: null });

      expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([1]);
      expect(store.error()).toBeNull();
      expect(store.loading()).toBe(false);
    });

    it('shows the banner once three retries have failed too', () => {
      store.load({ view: 'unread' });
      flushStatus(ctrl.expectOne(listRequest('unread')), 504);
      for (const delay of [2000, 5000, 10000]) {
        jest.advanceTimersByTime(delay);
        expect(store.error()).toBeNull();
        flushStatus(ctrl.expectOne(listRequest('unread')), 504);
      }

      expect(store.error()?.status).toBe(504);
      expect(store.loading()).toBe(false);
      jest.advanceTimersByTime(60000);
      ctrl.expectNone(() => true);
    });

    it('shows a 500 at once', () => {
      store.load({ view: 'unread' });
      flushStatus(ctrl.expectOne(listRequest('unread')), 500);

      expect(store.error()?.status).toBe(500);
    });

    it('drops a pending retry when the user switches lists', () => {
      store.load({ view: 'unread' });
      flushStatus(ctrl.expectOne(listRequest('unread')), 503);

      store.load({ view: 'all' });
      ctrl.expectOne(listRequest('all')).flush({ entries: [entry(2)], nextCursor: null });
      jest.advanceTimersByTime(20000);

      ctrl.expectNone(listRequest('unread'));
      expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([2]);
      expect(store.error()).toBeNull();
    });

    it('drops a pending retry when the signed-in identity changes', () => {
      store.load({ view: 'unread' });
      flushStatus(ctrl.expectOne(listRequest('unread')), 503);

      tokens.set('account-b.jwt');
      TestBed.tick();
      jest.advanceTimersByTime(20000);

      ctrl.expectNone(listRequest('unread'));
    });
  });

  describe('when the signed-in identity changes (#1135)', () => {
    const entriesRequest = (request: { url: string }): boolean =>
      request.url === 'https://api.test/api/entries';

    const loadAsAccountA = (): void => {
      store.load({ view: 'all' });
      ctrl
        .expectOne(entriesRequest)
        .flush({ entries: [entry(1), entry(2)], nextCursor: 'C1', matchedWords: ['rust'] });
    };

    const signInAsAccountB = (): void => {
      tokens.clear();
      TestBed.tick();
      tokens.set('account-b.jwt');
      TestBed.tick();
    };

    it('shows the next account a loading list, never the previous rows', () => {
      loadAsAccountA();

      signInAsAccountB();
      store.load({ view: 'all' });

      expect(store.entries()).toEqual([]);
      expect(store.loading()).toBe(true);
      ctrl.expectOne(entriesRequest).flush({ entries: [entry(9)], nextCursor: null });
      expect(store.entries().map((listedEntry) => listedEntry.id)).toEqual([9]);
    });

    it('drops the cursor, the matched words and a pending retry', () => {
      loadAsAccountA();
      store.loadMore();
      ctrl
        .expectOne(entriesRequest)
        .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

      tokens.clear();
      TestBed.tick();
      store.retry();
      store.loadMore();

      expect(store.nextCursor()).toBeNull();
      expect(store.matchedWords()).toEqual([]);
      expect(store.error()).toBeNull();
      ctrl.expectNone(entriesRequest);
    });

    it('cancels a list request still on the wire when the previous account signs out', () => {
      store.load({ view: 'all' });
      const late = ctrl.expectOne(entriesRequest);

      tokens.clear();
      TestBed.tick();

      expect(late.cancelled).toBe(true);

      expect(store.entries()).toEqual([]);
      expect(store.loading()).toBe(false);
    });

    it("does not lay the previous account's in-flight patch over the next account's row", () => {
      loadAsAccountA();
      store.setState(1, { isFavorite: true });
      const patch = ctrl.expectOne('https://api.test/api/entries/1/state');

      signInAsAccountB();
      store.load({ view: 'all' });
      ctrl.expectOne(entriesRequest).flush({ entries: [entry(1)], nextCursor: null });

      expect(store.entries()[0].isFavorite).toBe(false);
      patch.flush({});
    });
  });

  describe('voting on a Lemmy post (#2218)', () => {
    const votePath = 'https://api.test/api/entries/1/vote';

    const loadVotable = (myVote: VoteValue | null = 0): void => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1, { score: 10, myVote })], nextCursor: null });
      answerStates(entry(1, { score: 10, myVote }));
    };

    it('setsAVoteAtOnceAndTakesTheScoreFromTheAnswer', () => {
      loadVotable();

      socialActs.setVote(store.entries()[0], 1, { onFailed: () => undefined });

      expect(store.entries()[0]).toMatchObject({ myVote: 1, score: 10 });
      const request = ctrl.expectOne(votePath);
      expect(request.request.method).toBe('PUT');
      expect(request.request.body).toEqual({ score: 1 });
      request.flush({ myVote: 1, score: 11 });
      expect(store.entries()[0]).toMatchObject({ myVote: 1, score: 11 });
    });

    it('takes a flipped vote’s score from the answer', () => {
      loadVotable(1);

      socialActs.setVote(store.entries()[0], -1, { onFailed: () => undefined });
      ctrl.expectOne(votePath).flush({ myVote: -1, score: 8 });

      expect(store.entries()[0]).toMatchObject({ myVote: -1, score: 8 });
    });

    it('restoresTheVoteAndScoreOnFailure', () => {
      loadVotable();
      const problems: string[] = [];

      socialActs.setVote(store.entries()[0], 1, {
        onFailed: (problem) => problems.push(problem.title),
      });
      ctrl
        .expectOne(votePath)
        .flush(
          { type: 'social_post_not_found', title: 'Post no longer available', status: 404 },
          { status: 404, statusText: 'Not Found' },
        );

      expect(store.entries()[0]).toMatchObject({ myVote: 0, score: 10 });
      expect(problems).toEqual(['Post no longer available']);
    });

    it('dropsAVoteWhileOneIsOnTheWire', () => {
      loadVotable();
      socialActs.setVote(store.entries()[0], 1, { onFailed: () => undefined });
      const first = ctrl.expectOne(votePath);

      socialActs.setVote(store.entries()[0], -1, { onFailed: () => undefined });

      ctrl.expectNone(votePath);
      expect(store.entries()[0]).toMatchObject({ myVote: 1, score: 10 });
      first.flush({ myVote: 1, score: 11 });
    });

    it('ignoresAnEntryWithoutAVote', () => {
      loadVotable(null);

      socialActs.setVote(store.entries()[0], 1, { onFailed: () => undefined });

      ctrl.expectNone(votePath);
      expect(store.entries()[0]).toMatchObject({ myVote: null, score: 10 });
    });

    it('refreshesTheVoteFromTheNetwork', () => {
      loadVotable(0);

      socialActs.refreshVote(store.entries()[0]);
      const request = ctrl.expectOne(votePath);
      expect(request.request.method).toBe('GET');
      request.flush({ myVote: -1, score: 42 });

      expect(store.entries()[0]).toMatchObject({ myVote: -1, score: 42 });
    });

    it('adoptsTheNetworksScoreWhenTheVoteIsUnchanged', () => {
      loadVotable(0);

      socialActs.refreshVote(store.entries()[0]);
      ctrl.expectOne(votePath).flush({ myVote: 0, score: 42 });

      expect(store.entries()[0]).toMatchObject({ myVote: 0, score: 42 });
    });

    it('staysSilentWhenTheRefreshFails', () => {
      loadVotable(0);

      socialActs.refreshVote(store.entries()[0]);
      ctrl.expectOne(votePath).flush({}, { status: 500, statusText: 'Server Error' });

      expect(store.entries()[0].myVote).toBe(0);
      expect(store.error()).toBeNull();
    });

    it('asksNothingForAnEntryWithoutAVote', () => {
      loadVotable(null);

      socialActs.refreshVote(store.entries()[0]);

      ctrl.expectNone(votePath);
    });

    it('lets a vote on the wire win over the network report', () => {
      loadVotable(0);
      socialActs.refreshVote(store.entries()[0]);
      socialActs.setVote(store.entries()[0], 1, { onFailed: () => undefined });
      const cast = ctrl.expectOne({ method: 'PUT', url: votePath });

      ctrl.expectOne({ method: 'GET', url: votePath }).flush({ myVote: -1, score: 9 });

      expect(store.entries()[0]).toMatchObject({ myVote: 1, score: 10 });
      cast.flush({ myVote: 1, score: 11 });
    });

    const homeUrl = 'https://home.test/post/9';

    it('adoptsTheHomeAddressTheReadReports', () => {
      loadVotable(0);

      socialActs.refreshVote(store.entries()[0]);
      ctrl.expectOne(votePath).flush({ myVote: 0, score: 42, discussionHomeUrl: homeUrl });

      expect(store.entries()[0].discussionHomeUrl).toBe(homeUrl);
    });

    it('adoptsTheHomeAddressEvenWhenAVoteIsOnTheWire', () => {
      loadVotable(0);
      socialActs.refreshVote(store.entries()[0]);
      socialActs.setVote(store.entries()[0], 1, { onFailed: () => undefined });
      const cast = ctrl.expectOne({ method: 'PUT', url: votePath });

      ctrl
        .expectOne({ method: 'GET', url: votePath })
        .flush({ myVote: -1, score: 9, discussionHomeUrl: homeUrl });

      expect(store.entries()[0]).toMatchObject({
        myVote: 1,
        score: 10,
        discussionHomeUrl: homeUrl,
      });
      cast.flush({ myVote: 1, score: 11, discussionHomeUrl: homeUrl });
    });

    it('laysTheHomeAddressOnEveryCopyOfTheItem', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({
          entries: [
            entry(1, { score: 10, myVote: 0, canonicalItemId: 7 }),
            entry(2, { score: 10, myVote: 0, canonicalItemId: 7 }),
          ],
          nextCursor: null,
        });
      answerStates(entry(1, { score: 10, myVote: 0 }), entry(2, { score: 10, myVote: 0 }));

      socialActs.refreshVote(store.entries()[0]);
      ctrl.expectOne(votePath).flush({ myVote: 0, score: 10, discussionHomeUrl: homeUrl });

      expect(store.entries().map((row) => row.discussionHomeUrl)).toEqual([homeUrl, homeUrl]);
    });

    it('keepsTheHomeAddressACopyAlreadyHas', () => {
      const ownHome = 'https://own.test/post/3';
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({
          entries: [
            entry(1, { score: 10, myVote: 0, canonicalItemId: 7 }),
            entry(2, { score: 10, myVote: 0, canonicalItemId: 7, discussionHomeUrl: ownHome }),
          ],
          nextCursor: null,
        });
      answerStates(entry(1, { score: 10, myVote: 0 }), entry(2, { score: 10, myVote: 0 }));

      socialActs.refreshVote(store.entries()[0]);
      ctrl.expectOne(votePath).flush({ myVote: 0, score: 10, discussionHomeUrl: homeUrl });

      expect(store.entries().map((row) => row.discussionHomeUrl)).toEqual([homeUrl, ownHome]);
    });

    it('adoptsTheHomeAddressACastVoteReports', () => {
      loadVotable(0);

      socialActs.setVote(store.entries()[0], 1, { onFailed: () => undefined });
      ctrl.expectOne(votePath).flush({ myVote: 1, score: 11, discussionHomeUrl: homeUrl });

      expect(store.entries()[0].discussionHomeUrl).toBe(homeUrl);
    });

    it('keepsTheHomeAddressWhenTheAnswerHasNone', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({
          entries: [entry(1, { score: 42, myVote: 0, discussionHomeUrl: homeUrl })],
          nextCursor: null,
        });
      answerStates(entry(1, { score: 42, myVote: 0 }));
      const before = store.entries()[0];

      socialActs.refreshVote(before);
      ctrl.expectOne(votePath).flush({ myVote: 0, score: 42 });

      expect(store.entries()[0]).toBe(before);
    });
  });

  describe('liking a post (#1600)', () => {
    const post = (isLiked = false): EntryDto =>
      entry(1, {
        social: { network: 'bluesky', isLiked, canLike: true, isOwn: false },
      });

    const loadPost = (isLiked = false): void => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [post(isLiked)], nextCursor: null });
      answerStates(post(isLiked));
    };

    it('likes optimistically on its own route and keeps the like once the server agrees', () => {
      loadPost();

      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      expect(store.entries()[0].social?.isLiked).toBe(true);
      const like = ctrl.expectOne('https://api.test/api/entries/1/like');
      expect(like.request.method).toBe('PUT');
      like.flush({ isLiked: true });

      expect(store.entries()[0].social).toEqual({
        network: 'bluesky',
        isLiked: true,
        canLike: true,
        isOwn: false,
      });
    });

    it('unlikes on DELETE', () => {
      loadPost(true);

      socialActs.setLiked(store.entries()[0], false, { onFailed: () => undefined });

      expect(store.entries()[0].social?.isLiked).toBe(false);
      expect(ctrl.expectOne('https://api.test/api/entries/1/like').request.method).toBe('DELETE');
    });

    it('adopts the like the network reports without a request', () => {
      loadPost();

      socialActs.adoptLike(1, { from: false, to: true });

      expect(store.entries()[0].social?.isLiked).toBe(true);
      ctrl.expectNone('https://api.test/api/entries/1/like');
    });

    it('adopts a like taken back on the network', () => {
      loadPost(true);

      socialActs.adoptLike(1, { from: true, to: false });

      expect(store.entries()[0].social?.isLiked).toBe(false);
    });

    it('lets a like on the wire win over the network report', () => {
      loadPost();
      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      const like = ctrl.expectOne('https://api.test/api/entries/1/like');

      socialActs.adoptLike(1, { from: true, to: false });

      expect(store.entries()[0].social?.isLiked).toBe(true);
      like.flush({ isLiked: true });
    });

    it('leaves a like settled since the network was asked alone', () => {
      loadPost();
      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      ctrl.expectOne('https://api.test/api/entries/1/like').flush({ isLiked: true });

      socialActs.adoptLike(1, { from: false, to: false });

      expect(store.entries()[0].social?.isLiked).toBe(true);
    });

    it('keeps the post address on the own instance the network names', () => {
      loadPost();

      socialActs.adoptPostHomeUrl(1, 'https://m.home/@a/9');

      expect(store.entries()[0].social?.homeUrl).toBe('https://m.home/@a/9');
    });

    it('names no post address on an entry that is no post', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: null });

      socialActs.adoptPostHomeUrl(1, 'https://m.home/@a/9');

      expect(store.entries()[0].social).toBeNull();
    });

    it('keeps the row identity when the network agrees', () => {
      loadPost(true);
      const before = store.entries();

      socialActs.adoptLike(1, { from: true, to: true });

      expect(store.entries()).toBe(before);
    });

    it('keeps an in-flight like across a list reload that lands first', () => {
      loadPost();
      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      const like = ctrl.expectOne('https://api.test/api/entries/1/like');

      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [post(false)], nextCursor: null });

      expect(store.entries()[0].social?.isLiked).toBe(true);
      like.flush({ isLiked: true });
    });

    it('stops overlaying the like once the request has finished', () => {
      loadPost();
      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      ctrl.expectOne('https://api.test/api/entries/1/like').flush({ isLiked: true });

      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [post(false)], nextCursor: null });
      answerStates(post(false));

      expect(store.entries()[0].social?.isLiked).toBe(false);
    });

    it('puts the like back and hands the problem over when the network refuses', () => {
      loadPost();
      const problems: string[] = [];

      socialActs.setLiked(store.entries()[0], true, {
        onFailed: (problem) => problems.push(problem.title),
      });
      ctrl
        .expectOne('https://api.test/api/entries/1/like')
        .flush(
          { type: 'social_post_not_found', title: 'Post no longer available', status: 404 },
          { status: 404, statusText: 'Not Found' },
        );

      expect(store.entries()[0].social?.isLiked).toBe(false);
      expect(problems).toEqual(['Post no longer available']);
      expect(store.error()).toBeNull();
    });

    it('stops overlaying the like once the request has failed', () => {
      loadPost();
      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      ctrl
        .expectOne('https://api.test/api/entries/1/like')
        .flush({ title: 'Down', status: 500 }, { status: 500, statusText: 'Server Error' });

      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [post(true)], nextCursor: null });
      answerStates(post(true));

      expect(store.entries()[0].social?.isLiked).toBe(true);
    });

    it('drops a second click while the first like is still on the wire', () => {
      loadPost();
      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });
      const like = ctrl.expectOne('https://api.test/api/entries/1/like');

      socialActs.setLiked(store.entries()[0], false, { onFailed: () => undefined });

      ctrl.expectNone('https://api.test/api/entries/1/like');
      expect(store.entries()[0].social?.isLiked).toBe(true);
      like.flush({ isLiked: true });
      socialActs.setLiked(store.entries()[0], false, { onFailed: () => undefined });
      expect(ctrl.expectOne('https://api.test/api/entries/1/like').request.method).toBe('DELETE');
    });

    describe('a copy shown inside another row (duplicates)', () => {
      const copy = (isLiked = false): EntryDto =>
        entry(2, {
          social: { network: 'mastodon', isLiked, canLike: true, isOwn: false },
        });

      const loadRowWithCopy = (): void => {
        store.load({ view: 'all' });
        ctrl
          .expectOne((request) => request.url === 'https://api.test/api/entries')
          .flush({ entries: [entry(1, { duplicates: [copy()] })], nextCursor: null });
        answerStates(entry(1), copy());
      };

      it('likes the copy inside the row that holds it', () => {
        loadRowWithCopy();

        socialActs.setLiked(copy(), true, { onFailed: () => undefined });

        expect(store.entries()[0].duplicates?.[0].social?.isLiked).toBe(true);
        ctrl.expectOne('https://api.test/api/entries/2/like').flush({ isLiked: true });
        expect(store.entries()[0].duplicates?.[0].social?.isLiked).toBe(true);
      });

      it('adopts the network like on the copy inside the row that holds it', () => {
        loadRowWithCopy();

        socialActs.adoptLike(2, { from: false, to: true });

        expect(store.entries()[0].duplicates?.[0].social?.isLiked).toBe(true);
      });

      it('puts the copy back when the network refuses the like', () => {
        loadRowWithCopy();

        socialActs.setLiked(copy(), true, { onFailed: () => undefined });
        expect(store.entries()[0].duplicates?.[0].social?.isLiked).toBe(true);
        ctrl
          .expectOne('https://api.test/api/entries/2/like')
          .flush({ title: 'Down', status: 500 }, { status: 500, statusText: 'Server Error' });

        expect(store.entries()[0].duplicates?.[0].social?.isLiked).toBe(false);
      });

      it('patches a flag on the copy and puts it back when the PATCH fails', () => {
        loadRowWithCopy();

        store.setState(2, { isFavorite: true });

        expect(store.entries()[0].duplicates?.[0].isFavorite).toBe(true);
        ctrl
          .expectOne('https://api.test/api/entries/2/state')
          .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
        expect(store.entries()[0].duplicates?.[0].isFavorite).toBe(false);
        expect(store.error()).not.toBeNull();
      });

      it("keeps the copy's in-flight like across a list reload that lands first", () => {
        loadRowWithCopy();
        socialActs.setLiked(copy(), true, { onFailed: () => undefined });
        const like = ctrl.expectOne('https://api.test/api/entries/2/like');

        loadRowWithCopy();

        expect(store.entries()[0].duplicates?.[0].social?.isLiked).toBe(true);
        like.flush({ isLiked: true });
      });

      it('leaves a row without the copy as it was', () => {
        store.load({ view: 'all' });
        ctrl
          .expectOne((request) => request.url === 'https://api.test/api/entries')
          .flush({ entries: [entry(1, { duplicates: [entry(3)] }), entry(4)], nextCursor: null });
        const before = store.entries();

        socialActs.setLiked(copy(), true, { onFailed: () => undefined });
        ctrl.expectOne('https://api.test/api/entries/2/like').flush({ isLiked: true });

        expect(store.entries()).toBe(before);
      });
    });

    it('keeps a like of an entry that is no social post as a local like', () => {
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [entry(1)], nextCursor: null });

      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });

      expect(store.entries()[0].isLiked).toBe(true);
      ctrl
        .expectOne('https://api.test/api/entries/1/like')
        .flush({ isLiked: true, likeCount: null });
      expect(store.entries()[0].isLiked).toBe(true);
    });

    it('keeps a local like for a post the user has no account to like from (#1615)', () => {
      const unlikeable = entry(1, {
        social: { network: 'bluesky', isLiked: false, canLike: false, isOwn: false },
      });
      store.load({ view: 'all' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/entries')
        .flush({ entries: [unlikeable], nextCursor: null });
      answerStates(unlikeable);

      socialActs.setLiked(store.entries()[0], true, { onFailed: () => undefined });

      ctrl
        .expectOne('https://api.test/api/entries/1/like')
        .flush({ isLiked: true, likeCount: null });
      expect(store.entries()[0].isLiked).toBe(true);
      expect(store.entries()[0].social?.isLiked).toBe(false);
    });
  });

  describe('a Trending story (#2017, #2128, #2328)', () => {
    const storyOfThree = (id: number) =>
      aStory({
        id,
        articles: [1, 2, 3].map((position) => aStoryArticle({ id: id * 10 + position })),
      });
    const loadStories = (stories: TrendingStoryDto[], window: 'day' | 'week' = 'day') => {
      store.load({ view: 'trending', window });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/trending')
        .flush({ window, builtAt: null, stories });
      answerStates(...stories.flatMap((story) => story.articles));
    };
    const firstStory = (): TrendingStoryDto => {
      const story = storyOf(store.items()[0]);
      if (story === null) throw new Error('the list holds no story');
      return story;
    };
    const storyWithPost = () => ({ ...storyOfThree(4), posts: [entry(7)] });

    it("finds a story's post among the list's entries", () => {
      loadStories([storyWithPost()]);

      expect(store.entry(7)).toMatchObject(entry(7));
      expect(store.entries().map((listed) => listed.id)).toEqual([41, 42, 43, 7]);
    });

    it("shows a change of a story's post on the story", () => {
      loadStories([storyWithPost()]);

      store.setState(7, { isViewed: true });

      expect(firstStory().posts[0].isViewed).toBe(true);
      ctrl.expectOne('https://api.test/api/entries/7/state');
    });

    it("loads the reader's states for a story's posts too", () => {
      store.load({ view: 'trending', window: 'day' });
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/trending')
        .flush({ window: 'day', builtAt: null, stories: [storyWithPost()] });

      const asked = ctrl.expectOne('https://api.test/api/entries/state');

      expect(asked.request.body).toEqual({ ids: [41, 42, 43, 7] });
    });

    it('loads a Trending page as story items', () => {
      const story = storyOfThree(4);
      loadStories([story]);

      expect(store.items()).toEqual([story]);
      expect(store.entries().map((article) => article.id)).toEqual([41, 42, 43]);
    });

    it("marking a story's second article viewed patches it inside the story", () => {
      loadStories([storyOfThree(4)]);
      const lead = firstStory().articles[0];

      store.setState(42, { isViewed: true });

      expect(firstStory().articles[1].isViewed).toBe(true);
      expect(firstStory().articles[0]).toBe(lead);
      ctrl.expectOne('https://api.test/api/entries/42/state');
    });

    it('keeps a story the patch does not reach as it was', () => {
      loadStories([storyOfThree(4), storyOfThree(5)]);
      const untouched = storyOf(store.items()[1]);

      store.setState(42, { isViewed: true });

      expect(storyOf(store.items()[1])).toBe(untouched);
      ctrl.expectOne('https://api.test/api/entries/42/state');
    });

    it('an in-flight patch survives a Trending reload', () => {
      loadStories([storyOfThree(4)]);
      store.setState(42, { isFavorite: true });
      const patch = ctrl.expectOne('https://api.test/api/entries/42/state');

      store.reload();
      ctrl
        .expectOne((request) => request.url === 'https://api.test/api/trending')
        .flush({ window: 'day', builtAt: null, stories: [storyOfThree(4)] });

      expect(firstStory().articles[1].isFavorite).toBe(true);
      expect(store.entry(42)?.isFavorite).toBe(true);
      patch.flush({});
    });
  });
  describe('the landed-list hook', () => {
    const storyUrl = 'https://api.test/api/entries/trending-stories/42';
    const story = { view: 'all' as const, storyId: 42 };
    const storyRequest = () => ctrl.expectOne((request) => request.url === storyUrl);
    const storyPage = {
      entries: [entry(1)],
      nextCursor: 'C1',
      lastOpenedAt: '2026-11-16T08:00:00+00:00',
      newEntryIds: [],
    };
    let landed: LandedList[];
    beforeEach(() => {
      landed = [];
      store.listLanded.subscribe((list) => landed.push(list));
    });

    it('announces each first page as it lands, with its query', () => {
      store.load(story);
      expect(landed).toEqual([]);
      storyRequest().flush(storyPage);

      expect(landed).toEqual([{ query: story, page: { ...listPageOf(storyPage), debug: null } }]);
      expect(store.entries().map((row) => row.id)).toEqual([1]);
    });

    it('announces no appended page', () => {
      store.load(story);
      storyRequest().flush(storyPage);

      store.loadMore();
      storyRequest().flush({ ...storyPage, entries: [entry(2)], nextCursor: null });

      expect(landed).toHaveLength(1);
    });

    it('announces a failed load with its query and no page', () => {
      store.load(story);
      storyRequest().flush(
        { type: 'trending_story_not_followed', title: 'Trending story not followed', status: 404 },
        { status: 404, statusText: 'Not Found' },
      );

      expect(landed).toEqual([{ query: story, page: null }]);
      expect(store.error()?.type).toBe('trending_story_not_followed');
    });
  });
});
