import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../core/api';
import { transientGatewayRetryInterceptor } from '../core/http/retry-transient-gateway-errors';
import { OpenedUrl, ReaderApi } from './reader-api';
import { leadOf } from './state/list-item';
import { ListPage } from './state/list-page';
import { PAGE_SIZE } from './list/paging';
import { ReaderContent } from './models';
import { Observable } from 'rxjs';
import {
  A_READER_TOKEN,
  anEntry,
  anEntryState,
  aStory,
  aStoryArticle,
} from '../../testing/entry-testing';
import { refreshReport } from '../../testing/refresh-report';

describe('ReaderApi', () => {
  let api: ReaderApi;
  let ctrl: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([transientGatewayRetryInterceptor])),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(ReaderApi);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it('GETs subscriptions', () => {
    api.subscriptions().subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({ subscriptions: [] });
  });

  it('POSTs the ids to complete and answers with the finished rows', () => {
    let rows: unknown;
    api.complete([4, 2]).subscribe((entries) => (rows = entries));
    const testRequest = ctrl.expectOne('https://api.test/api/entries/complete');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ ids: [4, 2] });
    testRequest.flush({ entries: [{ id: 4 }] });

    expect(rows).toEqual([{ id: 4 }]);
  });

  describe('transient gateway failures (#1420)', () => {
    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    it.each<[string, () => Observable<unknown>, string]>([
      ['subscriptions', () => api.subscriptions(), 'https://api.test/api/subscriptions'],
      ['counts', () => api.subscriptionCounts(), 'https://api.test/api/subscriptions/counts'],
      ['saved searches', () => api.savedSearches(), 'https://api.test/api/saved-searches'],
    ])('retries the sidebar %s read after a 503', (_name, read, url) => {
      const responses: unknown[] = [];
      read().subscribe((response) => responses.push(response));

      ctrl.expectOne(url).flush(null, { status: 503, statusText: 'Service Unavailable' });
      jest.advanceTimersByTime(2000);
      ctrl.expectOne(url).flush({});

      expect(responses).toEqual([{}]);
    });

    it('never retries a write', () => {
      const errors: unknown[] = [];
      api
        .subscribe({ url: 'https://example.com/feed' })
        .subscribe({ error: (error) => errors.push(error) });

      ctrl
        .expectOne('https://api.test/api/subscriptions')
        .flush(null, { status: 504, statusText: 'x' });
      jest.advanceTimersByTime(20000);

      expect(errors).toHaveLength(1);
    });
  });

  it('POSTs a subscribe URL', () => {
    api.subscribe({ url: 'https://example.com/feed' }).subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ url: 'https://example.com/feed' });
    testRequest.flush({ subscription: {} });
  });

  it('POSTs the address to discover, and only the address', () => {
    let result: unknown;
    api.discoverFeeds('https://example.com').subscribe((response) => (result = response));
    const testRequest = ctrl.expectOne('https://api.test/api/feeds/discover');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ url: 'https://example.com' });
    testRequest.flush({ candidates: [] });

    expect(result).toEqual({ candidates: [] });
  });

  it('includes tagIds in the subscribe body only when tags are selected', () => {
    api.subscribe({ url: 'https://example.com/feed', tagIds: [2, 5] }).subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(testRequest.request.body).toEqual({ url: 'https://example.com/feed', tagIds: [2, 5] });
    testRequest.flush({ subscription: {} });

    // An empty selection stays byte-compatible with the tag-less body.
    api.subscribe({ url: 'https://example.com/feed', tagIds: [] }).subscribe();
    expect(ctrl.expectOne('https://api.test/api/subscriptions').request.body).toEqual({
      url: 'https://example.com/feed',
    });
  });

  it('detects ReaderApi dropping a supplied WordPress title from the subscribe body', () => {
    api
      .subscribe({
        url: 'https://wp.example/wp-json/wp/v2/posts',
        format: 'wp-json',
        title: 'WordPress Example',
      })
      .subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(testRequest.request.body).toEqual({
      url: 'https://wp.example/wp-json/wp/v2/posts',
      format: 'wp-json',
      title: 'WordPress Example',
    });
    testRequest.flush({ subscription: {} });
  });

  it('GETs a single entry by id', () => {
    api.entry(514).subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/514');
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({ entry: {} });
  });

  it('GETs entries with only the set filters, cursor last', () => {
    api.entries({ view: 'unread', subscription: 7 }, 'CUR').subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('view')).toBe('unread');
    expect(testRequest.request.params.get('subscription')).toBe('7');
    expect(testRequest.request.params.get('tag')).toBeNull();
    expect(testRequest.request.params.get('cursor')).toBe('CUR');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('maps an entries response to items that equal its entries', () => {
    const entries = [anEntry({ id: 1 }), anEntry({ id: 2 })];
    let page: unknown;
    api.entries({ view: 'unread' }).subscribe((result) => (page = result));
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({
        entries,
        nextCursor: 'NEXT',
      });

    expect(page).toEqual({ items: entries, nextCursor: 'NEXT', debug: null });
  });

  it("reads the list's debug headers and times the request", () => {
    let page: ListPage | undefined;
    api.entries({ view: 'unread' }).subscribe((result) => (page = result));
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush(
        { entries: [], nextCursor: null },
        {
          headers: {
            'X-List-Source': 'cache',
            'X-List-Built-At': '2026-12-08T08:41:00Z',
            'X-List-Written-At': '2026-12-08T08:42:00Z',
            'Server-Timing': 'app;dur=6',
          },
        },
      );

    expect(page?.debug).toMatchObject({
      source: 'cache',
      builtAt: '2026-12-08T08:41:00Z',
      writtenAt: '2026-12-08T08:42:00Z',
      serverMs: 6,
    });
    expect(page?.debug?.totalMs).toBeGreaterThanOrEqual(0);
  });

  it('has no debug without the headers', () => {
    let page: ListPage | undefined;
    api.entries({ view: 'unread' }).subscribe((result) => (page = result));
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [], nextCursor: null });

    expect(page?.debug).toBeNull();
  });

  it('keeps what a story page adds to its entries', () => {
    let page: unknown;
    api.entries({ view: 'unread' }).subscribe((result) => (page = result));
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({
        entries: [],
        nextCursor: null,
        lastOpenedAt: '2026-11-18T08:00:00Z',
        newEntryIds: [3],
      });

    expect(page).toMatchObject({ items: [], lastOpenedAt: '2026-11-18T08:00:00Z' });
  });

  it("GETs a network's profile feeds with the feed kind", () => {
    api.entries({ view: 'all', network: 'mastodon', feedKind: 'profile' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('network')).toBe('mastodon');
    expect(testRequest.request.params.get('feedKind')).toBe('profile');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it("GETs a network's combined view by its name", () => {
    api.entries({ view: 'all', network: 'bluesky' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('network')).toBe('bluesky');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('GETs a favorites or kept list narrowed to a label or the unlabeled posts (#2581)', () => {
    api.entries({ view: 'favorites', label: 3 }).subscribe();
    api.entries({ view: 'kept', label: 'unlabeled' }).subscribe();
    const [byLabel, unlabeled] = ctrl.match(
      (request) => request.url === 'https://api.test/api/entries',
    );
    expect(byLabel.request.params.get('label')).toBe('3');
    expect(unlabeled.request.params.get('label')).toBe('unlabeled');
    expect(unlabeled.request.params.get('view')).toBe('kept');
    byLabel.flush({ entries: [], nextCursor: null });
    unlabeled.flush({ entries: [], nextCursor: null });
  });

  // #91: the STRATO host is slow, so the client asks for the biggest page the
  // backend allows rather than falling back to its smaller default.
  it('asks for a full page on both the first request and a paged one', () => {
    api.entries({ view: 'all' }).subscribe();
    api.entries({ view: 'all' }, 'CUR').subscribe();
    const reqs = ctrl.match((request) => request.url === 'https://api.test/api/entries');
    expect(reqs.map((testRequest) => testRequest.request.params.get('limit'))).toEqual([
      String(PAGE_SIZE),
      String(PAGE_SIZE),
    ]);
    for (const testRequest of reqs) testRequest.flush({ entries: [], nextCursor: null });
  });

  it('routes a query with q to the search endpoint', () => {
    api.entries({ view: 'all', q: 'testing' }).subscribe();
    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/entries/search',
    );
    expect(testRequest.request.params.get('q')).toBe('testing');
    expect(testRequest.request.params.get('limit')).toBe(String(PAGE_SIZE));
    expect(testRequest.request.params.has('view')).toBe(false);
    expect(testRequest.request.params.has('tag')).toBe(false);
    expect(testRequest.request.params.has('subscription')).toBe(false);
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('forwards a cursor on the search path', () => {
    api.entries({ view: 'all', q: 'testing' }, 'SEARCH_CUR').subscribe();
    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/entries/search',
    );
    expect(testRequest.request.params.get('q')).toBe('testing');
    expect(testRequest.request.params.get('cursor')).toBe('SEARCH_CUR');
    expect(testRequest.request.params.get('limit')).toBe(String(PAGE_SIZE));
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('forwards the unread refinement on the search path', () => {
    api.entries({ view: 'all', q: 'testing', unread: true }).subscribe();

    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/entries/search',
    );
    expect(testRequest.request.params.get('unread')).toBe('1');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('still routes a query without q to the main list', () => {
    api.entries({ view: 'favorites' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('view')).toBe('favorites');
    expect(testRequest.request.params.has('q')).toBe(false);
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('entryStates POSTs ids and unwraps states', () => {
    let states: unknown;
    api.entryStates([4, 2]).subscribe((answer) => (states = answer));
    const testRequest = ctrl.expectOne('https://api.test/api/entries/state');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ ids: [4, 2] });
    testRequest.flush({ states: [anEntryState({ id: 4 })] });

    expect(states).toEqual([anEntryState({ id: 4 })]);
  });

  it('PATCHes entry state', () => {
    api.updateState(3, { isFavorite: true }).subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/3/state');
    expect(testRequest.request.method).toBe('PATCH');
    expect(testRequest.request.body).toEqual({ isFavorite: true });
    testRequest.flush({
      state: {
        entryId: 3,
        isHidden: false,
        isFavorite: true,
        isKept: false,
        hiddenAt: null,
        isViewed: false,
        viewedAt: null,
      },
    });
  });

  it('POSTs mark-read with scope/until/id', () => {
    api.markRead({ scope: 'feed', id: 9 }, '2026-01-01T00:00:00Z').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/mark-read');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({
      scope: 'feed',
      until: '2026-01-01T00:00:00Z',
      id: 9,
    });
    testRequest.flush(null);
  });

  it('POSTs a network mark-read with scope/network/until', () => {
    api.markRead({ scope: 'network', network: 'mastodon' }, '2026-01-01T00:00:00Z').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/mark-read');
    expect(testRequest.request.body).toEqual({
      scope: 'network',
      network: 'mastodon',
      until: '2026-01-01T00:00:00Z',
    });
    testRequest.flush(null);
  });

  it('POSTs a group mark-read with scope/group/until', () => {
    api.markRead({ scope: 'group', group: 'tags' }, '2026-01-01T00:00:00Z').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/mark-read');
    expect(testRequest.request.body).toEqual({
      scope: 'group',
      group: 'tags',
      until: '2026-01-01T00:00:00Z',
    });
    testRequest.flush(null);
  });

  it('POSTs search mark-read with q/until', () => {
    api.markSearchRead('climate ', '2026-01-01T00:00:00Z').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/search/mark-read');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ q: 'climate ', until: '2026-01-01T00:00:00Z' });
    testRequest.flush(null);
  });

  it('POSTs for-you mark-read with until alone', () => {
    api.markForYouRead('2026-01-01T00:00:00Z').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/for-you/mark-read');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ until: '2026-01-01T00:00:00Z' });
    testRequest.flush(null);
  });

  it('asks the ranked feed for unread picks with a query flag', () => {
    api.entries({ view: 'for-you', unread: true }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.get('view')).toBe('for-you');
    expect(testRequest.request.params.get('unread')).toBe('1');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('POSTs Your stream mark-read with until alone', () => {
    api.markYourStreamRead('2026-11-27T10:00:00Z').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/entries/your-stream/mark-read');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ until: '2026-11-27T10:00:00Z' });
    testRequest.flush(null);
  });

  it('reads Your stream from its own endpoint with the unread flag', () => {
    api.entries({ view: 'your-stream', unread: true }).subscribe();
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/your-stream'),
    );
    expect(testRequest.request.params.get('unread')).toBe('1');
    expect(testRequest.request.params.get('view')).toBeNull();
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('reads the combined saved-search list from its own endpoint', () => {
    api.entries({ view: 'saved-searches' }).subscribe();
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/saved-searches'),
    );
    expect(testRequest.request.params.get('unread')).toBeNull();
    expect(testRequest.request.params.get('view')).toBeNull();
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('sends unread=1 when the list is filtered', () => {
    api.entries({ view: 'saved-searches', unread: true }).subscribe();
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/saved-searches'),
    );
    expect(testRequest.request.params.get('unread')).toBe('1');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('fetches a single saved search by id from its membership endpoint', () => {
    api.entries({ view: 'all', savedSearchId: 42 }).subscribe();
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/saved-searches/42'),
    );
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('fetches a followed Trending story by id, with the cursor, limit and order (#2128)', () => {
    let page: unknown = null;
    api
      .entries({ view: 'all', storyId: 42, order: 'oldest' }, 'C2')
      .subscribe((answer) => (page = answer));
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/trending-stories/42'),
    );
    expect(testRequest.request.method).toBe('GET');
    expect(testRequest.request.params.get('order')).toBe('asc');
    expect(testRequest.request.params.get('cursor')).toBe('C2');
    expect(testRequest.request.params.get('limit')).not.toBeNull();
    expect(testRequest.request.params.get('view')).toBeNull();
    const answer = {
      entries: [],
      nextCursor: null,
      lastOpenedAt: '2026-11-16T08:00:00+00:00',
      newEntryIds: [5],
    };
    testRequest.flush(answer);
    expect(page).toEqual({
      items: [],
      nextCursor: null,
      lastOpenedAt: answer.lastOpenedAt,
      newEntryIds: [5],
      debug: null,
    });
  });

  it('answers the Trending list query with its stories as items (#2328)', () => {
    let ids: number[] = [];
    api.entries({ view: 'trending', window: 'day' }).subscribe((page) => {
      ids = page.items.map((item) => leadOf(item).id);
    });
    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/trending',
    );
    expect(testRequest.request.params.get('window')).toBe('day');
    expect(testRequest.request.params.get('limit')).toBeNull();
    testRequest.flush({
      window: 'day',
      builtAt: null,
      stories: [
        aStory({ id: 3, outletCount: 3, articles: [aStoryArticle({ id: 9 })], leadEntryId: 9 }),
      ],
    });
    expect(ids).toEqual([9]);
  });

  it('asks for the day when the Trending query names no window (#2017)', () => {
    api.entries({ view: 'trending' }).subscribe();
    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/trending',
    );
    expect(testRequest.request.params.get('window')).toBe('day');
    testRequest.flush({ window: 'day', builtAt: null, stories: [] });
  });

  it('asks every list endpoint for oldest first only when the query says so', () => {
    api.entries({ view: 'all', order: 'oldest' }).subscribe();
    api.entries({ view: 'all', q: 'testing', order: 'oldest' }).subscribe();
    api.entries({ view: 'saved-searches', order: 'oldest' }).subscribe();
    api.entries({ view: 'all', savedSearchId: 42, order: 'oldest' }).subscribe();
    api.entries({ view: 'all', order: 'newest' }).subscribe();

    const requests = ctrl.match((request) =>
      request.url.startsWith('https://api.test/api/entries'),
    );
    expect(requests.map((testRequest) => testRequest.request.params.get('order'))).toEqual([
      'asc',
      'asc',
      'asc',
      'asc',
      null,
    ]);
    for (const request of requests) request.flush({ entries: [], nextCursor: null });
  });

  it('marks the combined saved-search list read with only a watermark', () => {
    api.markSavedSearchesRead('2026-09-01T10:00:00.000Z').subscribe();
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/saved-searches/mark-read'),
    );
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ until: '2026-09-01T10:00:00.000Z' });
    testRequest.flush(null);
  });

  it('posts the id list to mark-read-batch', () => {
    api.markEntriesRead([11, 22, 33]).subscribe();
    const testRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/entries/mark-read-batch'),
    );
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ ids: [11, 22, 33] });
    testRequest.flush(null);
  });

  it('sends no unread flag for a feed that shows everything', () => {
    api.entries({ view: 'all' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/entries');
    expect(testRequest.request.params.has('unread')).toBe(false);
    testRequest.flush({ entries: [], nextCursor: null });
  });

  it('POSTs refresh', () => {
    api.refresh().subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/refresh');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.params.has('feedId')).toBe(false);
    testRequest.flush(refreshReport());
  });

  it("scopes refresh to a network's profile feeds when given a feed kind", () => {
    api.refresh({ kind: 'network', network: 'mastodon', feedKind: 'profile' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.get('network')).toBe('mastodon');
    expect(testRequest.request.params.get('feedKind')).toBe('profile');
    testRequest.flush(refreshReport());
  });

  it("scopes refresh to a network's feeds when given a network", () => {
    api.refresh({ kind: 'network', network: 'mastodon' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.get('network')).toBe('mastodon');
    testRequest.flush(refreshReport());
  });

  it("scopes refresh to a sidebar section's feeds when given a group", () => {
    api.refresh({ kind: 'group', group: 'feeds' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.get('group')).toBe('feeds');
    testRequest.flush(refreshReport());
  });

  it('scopes refresh to never-fetched feeds when asked', () => {
    api.refresh({ kind: 'neverFetched' }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.params.get('neverFetched')).toBe('1');
    testRequest.flush(refreshReport());
  });

  it('scopes refresh to a single feed when given a feedId', () => {
    api.refresh({ kind: 'feed', feedId: 42 }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.params.get('feedId')).toBe('42');
    expect(testRequest.request.params.has('tag')).toBe(false);
    testRequest.flush(refreshReport({ progress: { done: 1, total: 1 }, fetched: 1 }));
  });

  it('scopes refresh to a tag when given a tagId', () => {
    api.refresh({ kind: 'tag', tagId: 3 }).subscribe();
    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/refresh');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.params.get('tag')).toBe('3');
    expect(testRequest.request.params.has('feedId')).toBe(false);
    testRequest.flush(refreshReport({ progress: { done: 1, total: 1 }, notModified: 1 }));
  });

  describe('ReaderApi management methods', () => {
    it('PATCHes a subscription update', () => {
      api.updateSubscription(7, { customTitle: 'My name', tagIds: [1, 2] }).subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/subscriptions/7');
      expect(testRequest.request.method).toBe('PATCH');
      expect(testRequest.request.body).toEqual({ customTitle: 'My name', tagIds: [1, 2] });
      testRequest.flush({ subscription: {} });
    });

    it('DELETEs a subscription', () => {
      api.deleteSubscription(7).subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/subscriptions/7');
      expect(testRequest.request.method).toBe('DELETE');
      testRequest.flush(null);
    });

    it('PATCHes a feed move onto the move-to-tag endpoint', () => {
      api.moveFeedToTag(7, { fromTagId: 1, toTagId: 2, position: 3 }).subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/subscriptions/7/move-to-tag');
      expect(testRequest.request.method).toBe('PATCH');
      expect(testRequest.request.body).toEqual({ fromTagId: 1, toTagId: 2, position: 3 });
      testRequest.flush({ subscription: {} });
    });

    it('GETs all tags', () => {
      api.tags().subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/tags');
      expect(testRequest.request.method).toBe('GET');
      testRequest.flush({ tags: [] });
    });

    it('POSTs a new tag', () => {
      api.createTag({ name: 'Tech', color: '#3f8676', icon: 'code', parentId: null }).subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/tags');
      expect(testRequest.request.method).toBe('POST');
      expect(testRequest.request.body).toEqual({
        name: 'Tech',
        color: '#3f8676',
        icon: 'code',
        parentId: null,
      });
      testRequest.flush({ tag: {} });
    });

    it('PATCHes a tag', () => {
      api.updateTag(3, { name: 'Tech', color: null, icon: null, parentId: null }).subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/tags/3');
      expect(testRequest.request.method).toBe('PATCH');
      testRequest.flush({ tag: {} });
    });

    it('DELETEs a tag', () => {
      api.deleteTag(3).subscribe();
      const testRequest = ctrl.expectOne('https://api.test/api/tags/3');
      expect(testRequest.request.method).toBe('DELETE');
      testRequest.flush(null);
    });
  });

  it('GETs reader content for an entry', () => {
    let received: ReaderContent | undefined;
    api.readerContent(42).subscribe((content) => (received = content));

    const testRequest = ctrl.expectOne((request) => request.url.endsWith('/api/entries/42/reader'));
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({
      status: 'failed',
      url: null,
      reason: 'no_url',
      detail: null,
      originalHero: null,
    } satisfies ReaderContent);

    expect(received?.status).toBe('failed');
  });

  it('POSTs the URL to open', () => {
    let received: OpenedUrl | undefined;
    api.openUrl('https://news.test/a?b=1#part').subscribe((opened) => (received = opened));

    const testRequest = ctrl.expectOne('https://api.test/api/reader/open');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ url: 'https://news.test/a?b=1#part' });
    testRequest.flush({ entryId: 12, link: null });

    expect(received).toEqual({ entryId: 12, link: null });
  });

  it('POSTs a signed url to save with its mark', () => {
    let received: { entryId: number } | undefined;
    api
      .savePage({ url: 'https://news.test/a', token: 'signed' }, 'kept')
      .subscribe((saved) => (received = saved));

    const testRequest = ctrl.expectOne('https://api.test/api/reader/save');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({
      url: 'https://news.test/a',
      token: 'signed',
      mark: 'kept',
    });
    testRequest.flush({ entryId: 12 });

    expect(received).toEqual({ entryId: 12 });
  });

  it('POSTs a signed url for its reader content, none of it in the address', () => {
    let received: ReaderContent | undefined;
    api
      .signedReaderContent({ url: 'https://news.test/a?b=1', token: A_READER_TOKEN })
      .subscribe((content) => (received = content));

    const testRequest = ctrl.expectOne((request) => request.url === 'https://api.test/api/reader');
    expect(testRequest.request.urlWithParams).toBe('https://api.test/api/reader');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({
      url: 'https://news.test/a?b=1',
      token: A_READER_TOKEN,
    });
    testRequest.flush({
      status: 'failed',
      url: null,
      reason: 'no_url',
      detail: null,
      originalHero: null,
    } satisfies ReaderContent);

    expect(received?.status).toBe('failed');
  });

  it('GETs comments for an entry', () => {
    let received: unknown;
    api.comments(7).subscribe((comments) => (received = comments));

    const testRequest = ctrl.expectOne('https://api.test/api/entries/7/comments');
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({ status: 'failed' });

    expect(received).toEqual({ status: 'failed' });
  });

  it('GETs refreshed comments with ?refresh=1', () => {
    api.comments(7, true).subscribe();

    const testRequest = ctrl.expectOne('https://api.test/api/entries/7/comments?refresh=1');
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({ status: 'failed' });
  });

  it('POSTs a feed preview request', () => {
    api.previewFeed('https://f').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/feeds/preview');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ url: 'https://f' });
    testRequest.flush({
      feed: {
        title: null,
        itemCount: 0,
        content: 'title-only',
        hasImages: false,
        items: [],
      },
    });
  });

  it('POSTs to start a recommendation run', () => {
    api.startRecommendations().subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/recommendations/runs');
    expect(testRequest.request.method).toBe('POST');
    testRequest.flush({
      status: 'pending',
      batchesTotal: null,
      batchesDone: 0,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
  });

  it('POSTs to resume a recommendation run', () => {
    api.resumeRecommendations().subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/recommendations/runs/resume');
    expect(testRequest.request.method).toBe('POST');
    testRequest.flush({
      status: 'running',
      batchesTotal: 3,
      batchesDone: 1,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
  });

  it('POSTs to tick a recommendation run', () => {
    api.tickRecommendations().subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/recommendations/runs/tick');
    expect(testRequest.request.method).toBe('POST');
    testRequest.flush({
      status: 'running',
      batchesTotal: 3,
      batchesDone: 1,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
  });

  it('GETs the current recommendation run', () => {
    api.currentRecommendations().subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/recommendations/runs/current');
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({
      status: 'none',
      batchesTotal: null,
      batchesDone: 0,
      error: null,
      background: false,
      streamedChars: 0,
      forYou: { totalCount: 0, generatedAt: null, newestRunId: null },
    });
  });
});
