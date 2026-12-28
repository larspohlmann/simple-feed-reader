import { NgZone, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Observable, Subject, of, throwError } from 'rxjs';
import { provideConnectivityForTest } from '../../../testing/connectivity-testing';
import { anEntry } from '../../../testing/entry-testing';
import { provideRouteListForTest } from '../../../testing/list-context-testing';
import { setVisibility } from '../../../testing/visibility-testing';
import { ListPreferences } from '../list/list-preferences.service';
import { EntryQuery } from '../models';
import { queryFromSelection } from '../query/entry-query';
import { Selection } from '../query/query';
import { ReaderApi } from '../reader-api';
import { ListItem } from '../state/list-item';
import { ListPage } from '../state/list-page';
import { RefreshService } from '../state/refresh.service';
import { SubscriptionRows } from '../state/subscription-rows';
import { makeSubscription } from '../testing/subscription.factory';
import { ListArrivals } from './list-arrivals.service';
import { LIST_CACHE_CATCH_UP_MS, NewPostsWatch } from './new-posts-watch.service';

const ALL_ITEMS: Selection = { kind: 'all', unread: false };
const FEEDS = new Map([
  [1, makeSubscription({ id: 1, social: { network: 'bluesky', kind: 'home', accountId: 4 } })],
  [2, makeSubscription({ id: 2 })],
]);

function rows(...ids: number[]): ListItem[] {
  return ids.map((id) => anEntry({ id }));
}

function pageOf(...ids: number[]): ListPage {
  return { items: rows(...ids), nextCursor: 'next' };
}

describe('NewPostsWatch (#3295)', () => {
  const selection = signal<Selection>(ALL_ITEMS);
  const items = signal<ListItem[]>([]);
  const loading = signal(false);
  const loadedAt = signal('');
  const arrivalMark = signal(57);
  const refreshing = signal(false);
  const offline = signal(false);
  const preferencesReady = signal(true);
  let readPage: jest.Mock<Observable<ListPage>, [EntryQuery]>;
  const prepend = jest.fn();
  const replaceWith = jest.fn();
  let watch: NewPostsWatch;

  /** Runs the effects, then lets a read that answered at once land: a resource takes its answer in a microtask. */
  async function settle(): Promise<void> {
    TestBed.tick();
    await jest.advanceTimersByTimeAsync(0);
    TestBed.tick();
  }

  function moveMark(to = arrivalMark() + 1): Promise<void> {
    arrivalMark.set(to);
    return settle();
  }

  async function reloadList(at: string): Promise<void> {
    loading.set(true);
    loadedAt.set(at);
    await settle();
    loading.set(false);
    await settle();
  }

  async function elapse(ms: number): Promise<void> {
    await jest.advanceTimersByTimeAsync(ms);
    await settle();
  }

  async function expectNoReadUntil(lift: () => void): Promise<void> {
    await settle();
    await moveMark();
    expect(readPage).not.toHaveBeenCalled();
    expect(watch.pending()).toBeNull();

    lift();
    await settle();
    expect(readPage).toHaveBeenCalledTimes(1);
  }

  beforeEach(() => {
    jest.useFakeTimers();
    setVisibility('visible');
    selection.set(ALL_ITEMS);
    items.set(rows(5, 4));
    loading.set(false);
    loadedAt.set('load-1');
    arrivalMark.set(57);
    refreshing.set(false);
    offline.set(false);
    preferencesReady.set(true);
    readPage = jest.fn<Observable<ListPage>, [EntryQuery]>(() => of(pageOf(7, 6, 5)));
    prepend.mockClear();
    replaceWith.mockClear();
    TestBed.configureTestingModule({
      providers: [
        NewPostsWatch,
        ...provideRouteListForTest({ items, loading, loadedAt, prepend, replaceWith }, selection),
        ...provideConnectivityForTest(offline),
        { provide: ListArrivals, useValue: { mark: arrivalMark } },
        { provide: SubscriptionRows, useValue: { find: (id: number) => FEEDS.get(id) ?? null } },
        { provide: ReaderApi, useValue: { entries: readPage } },
        { provide: RefreshService, useValue: { running: refreshing } },
        { provide: ListPreferences, useValue: { ready: preferencesReady } },
      ],
    });
    watch = TestBed.inject(NgZone).run(() => TestBed.inject(NewPostsWatch));
  });

  afterEach(() => {
    setVisibility('visible');
    jest.useRealTimers();
  });

  it('reads nothing while the arrival mark stands', async () => {
    await settle();
    await elapse(LIST_CACHE_CATCH_UP_MS);

    expect(readPage).not.toHaveBeenCalled();
    expect(watch.pending()).toBeNull();
  });

  it('counts the rows the list lacks once the mark moved', async () => {
    await settle();
    await moveMark();

    expect(watch.pending()).toEqual({ count: 2, more: false });
    expect(readPage).toHaveBeenCalledTimes(1);
    expect(readPage).toHaveBeenCalledWith(queryFromSelection(selection()));
  });

  it('does not take the first counts for a move', async () => {
    arrivalMark.set(0);
    await reloadList('load-2');

    await moveMark(57);
    expect(readPage).not.toHaveBeenCalled();

    await moveMark(58);
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('reads after a drop too', async () => {
    await settle();
    await moveMark(40);

    expect(readPage).toHaveBeenCalledTimes(1);
    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('does not take the mark of another list for a move', async () => {
    await settle();
    selection.set({ kind: 'favorites' });
    arrivalMark.set(12);
    await reloadList('load-2');
    expect(readPage).not.toHaveBeenCalled();

    await moveMark(13);
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  describe('stays quiet', () => {
    it.each<[string, Selection]>([
      ['on a ranked list', { kind: 'for-you', unread: false }],
      ['oldest first', { ...ALL_ITEMS, order: 'oldest' }],
    ])('%s', async (_name, unwatched) => {
      selection.set(unwatched);
      await settle();
      await moveMark();
      expect(readPage).not.toHaveBeenCalled();

      selection.set(ALL_ITEMS);
      await settle();
      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('on a list without rows', async () => {
      items.set([]);
      await expectNoReadUntil(() => items.set(rows(5, 4)));
    });

    it('while the list loads, whose answer holds what arrived meanwhile', async () => {
      loading.set(true);
      await settle();
      await moveMark();
      loading.set(false);
      await settle();
      expect(readPage).not.toHaveBeenCalled();

      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('on a switch to a list with another mark, before its load has begun', async () => {
      await settle();
      selection.set({ kind: 'subscription', id: 3, unread: false });
      await moveMark();
      expect(readPage).not.toHaveBeenCalled();
    });

    it('while a refresh runs', async () => {
      refreshing.set(true);
      await expectNoReadUntil(() => refreshing.set(false));
    });

    it('offline', async () => {
      offline.set(true);
      await expectNoReadUntil(() => offline.set(false));
    });

    it('until the preferences are ready', async () => {
      preferencesReady.set(false);
      await expectNoReadUntil(() => preferencesReady.set(true));
    });
  });

  it('keeps a change made offline', async () => {
    await settle();
    offline.set(true);
    await moveMark(58);
    await moveMark(57);
    expect(readPage).not.toHaveBeenCalled();

    offline.set(false);
    await settle();

    expect(readPage).toHaveBeenCalledTimes(1);
  });

  describe('in a hidden tab (#3299)', () => {
    beforeEach(async () => {
      await settle();
      setVisibility('hidden');
    });

    it('finds the posts that arrive', async () => {
      await moveMark();

      expect(watch.pending()).toEqual({ count: 2, more: false });
      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('looks no further once it has found some, until the reader is back', async () => {
      await moveMark();
      await moveMark();
      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(1);
      expect(watch.pending()).toEqual({ count: 2, more: false });

      readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
      setVisibility('visible');
      await settle();

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 3, more: false });
    });

    it('goes on looking while it has found none', async () => {
      readPage.mockReturnValueOnce(of(pageOf(5, 4, 3)));
      await moveMark();
      expect(watch.pending()).toBeNull();

      await moveMark();

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('goes on looking after reads that failed, whatever it found before', async () => {
      await moveMark();
      await reloadList('load-2');
      readPage.mockReturnValue(throwError(() => new Error('gateway')));
      await moveMark();
      await elapse(LIST_CACHE_CATCH_UP_MS);
      expect(readPage).toHaveBeenCalledTimes(3);

      readPage.mockReturnValue(of(pageOf(7, 6, 5)));
      await moveMark();

      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('looks again after its posts were put above the list', async () => {
      setVisibility('visible');
      await moveMark();
      await elapse(LIST_CACHE_CATCH_UP_MS);
      watch.show();
      items.set(rows(7, 6, 5, 4));
      loadedAt.set('prepended');
      await settle();
      expect(watch.pending()).toBeNull();

      setVisibility('hidden');
      readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
      await moveMark();

      expect(watch.pending()).toEqual({ count: 1, more: false });
    });

    it('reads nothing on the return when nothing more arrived', async () => {
      await moveMark();

      setVisibility('visible');
      await settle();

      expect(readPage).toHaveBeenCalledTimes(1);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('looks again after a load, whatever it found before', async () => {
      await moveMark();
      await reloadList('load-2');
      expect(watch.pending()).toBeNull();

      await moveMark();

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });
  });

  it('holds the count when the tab hides', async () => {
    await settle();
    await moveMark();

    setVisibility('hidden');
    await moveMark();

    expect(watch.pending()).toEqual({ count: 2, more: false });
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  describe('the second read, for a list cache that was late', () => {
    it('reads once more when the list cache has caught up', async () => {
      readPage.mockReturnValueOnce(of(pageOf(5, 4, 3)));
      await settle();
      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(1);
      expect(watch.pending()).toBeNull();

      await elapse(LIST_CACHE_CATCH_UP_MS - 1);
      expect(readPage).toHaveBeenCalledTimes(1);

      await elapse(1);
      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });

      await elapse(2 * LIST_CACHE_CATCH_UP_MS);
      expect(readPage).toHaveBeenCalledTimes(2);
    });

    it('is dropped when the list loads', async () => {
      await settle();
      await moveMark();
      expect(jest.getTimerCount()).toBe(1);

      await reloadList('load-2');
      expect(jest.getTimerCount()).toBe(0);
      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('goes out in a tab that has hidden meanwhile', async () => {
      await settle();
      await moveMark();

      setVisibility('hidden');
      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(2);
    });

    it('starts over on a further change', async () => {
      await settle();
      await moveMark();
      await elapse(LIST_CACHE_CATCH_UP_MS - 1);

      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(2);

      await elapse(LIST_CACHE_CATCH_UP_MS - 1);
      expect(readPage).toHaveBeenCalledTimes(2);

      await elapse(1);
      expect(readPage).toHaveBeenCalledTimes(3);
    });

    it('leaves the zone stable while it waits', async () => {
      jest.useRealTimers();
      const zone = TestBed.inject(NgZone);
      zone.run(() => TestBed.tick());

      arrivalMark.set(58);
      zone.run(() => TestBed.tick());

      expect(readPage).toHaveBeenCalledTimes(1);
      expect(zone.hasPendingMacrotasks).toBe(false);
    });

    it('asks inside the zone, so that its answer reaches the screen', async () => {
      await settle();
      await moveMark();
      let askedInZone = false;
      readPage.mockImplementation(() => {
        askedInZone = NgZone.isInAngularZone();
        return of(pageOf(7, 6, 5));
      });

      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(askedInZone).toBe(true);
    });
  });

  it('does not read again when a shown row changes', async () => {
    await settle();
    await moveMark();
    const pending = watch.pending();

    items.set(rows(5, 4));
    await settle();

    expect(readPage).toHaveBeenCalledTimes(1);
    expect(pending).toEqual({ count: 2, more: false });
    expect(watch.pending()).toBe(pending);
  });

  describe('showing the posts (#3300)', () => {
    it('puts them above the list, as of when their page was read', async () => {
      jest.setSystemTime(new Date('2026-12-27T14:00:00Z'));
      const answer = new Subject<ListPage>();
      readPage.mockReturnValue(answer);
      await settle();
      await moveMark();
      await elapse(20_000);
      answer.next(pageOf(7, 6, 5));
      await settle();

      watch.show();

      expect(prepend.mock.calls).toEqual([[rows(7, 6), '2026-12-27T14:00:00Z']]);
      expect(replaceWith).not.toHaveBeenCalled();
    });

    it('puts their page in place of the list when they fill it, which would leave a gap below them', async () => {
      jest.setSystemTime(new Date('2026-12-27T14:00:00Z'));
      readPage.mockReturnValue(of(pageOf(9, 8, 7)));
      await settle();
      await moveMark();
      expect(watch.pending()).toEqual({ count: 3, more: true });

      watch.show();

      expect(replaceWith.mock.calls).toEqual([[pageOf(9, 8, 7), '2026-12-27T14:00:00Z', []]]);
      expect(prepend).not.toHaveBeenCalled();
    });

    it.each<[string, Selection]>([
      ['a network', { kind: 'network', network: 'bluesky', unread: false }],
      ['a network feed', { kind: 'subscription', id: 1, unread: false }],
    ])(
      'puts their page in place of the list of %s, where a new post can belong between older ones (#3326)',
      async (_list, networkList) => {
        selection.set(networkList);
        await settle();
        await moveMark();
        expect(watch.pending()).toEqual({ count: 2, more: false });

        watch.show();

        expect(replaceWith.mock.calls).toEqual([[pageOf(7, 6, 5), expect.any(String), rows(7, 6)]]);
        expect(prepend).not.toHaveBeenCalled();
      },
    );

    it('puts them above the list of an ordinary feed', async () => {
      selection.set({ kind: 'subscription', id: 2, unread: false });
      await settle();
      await moveMark();

      watch.show();

      expect(prepend).toHaveBeenCalledTimes(1);
      expect(replaceWith).not.toHaveBeenCalled();
    });

    it('tells which rows wait', async () => {
      await settle();
      expect(watch.waitingRows()).toEqual([]);

      await moveMark();
      expect(watch.waitingRows()).toEqual(rows(7, 6));
    });

    it('does nothing with none on offer', async () => {
      await settle();

      watch.show();

      expect(prepend).not.toHaveBeenCalled();
      expect(replaceWith).not.toHaveBeenCalled();
    });
  });

  it('keeps the count while a newer read is out', async () => {
    await settle();
    await moveMark();
    expect(watch.pending()).toEqual({ count: 2, more: false });
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);

    await moveMark();
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toEqual({ count: 2, more: false });

    answer.next(pageOf(8, 7, 6, 5));
    await settle();
    expect(watch.pending()).toEqual({ count: 3, more: false });
  });

  it('stays closed for as long as the list is open', async () => {
    readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
    await settle();
    await moveMark();
    expect(watch.pending()).not.toBeNull();

    watch.dismiss();
    expect(watch.pending()).toBeNull();

    const expectStillClosed = async (): Promise<void> => {
      await moveMark();
      await moveMark();
      expect(watch.pending()).toBeNull();
      expect(readPage).toHaveBeenCalledTimes(1);
    };
    await expectStillClosed();
    await elapse(LIST_CACHE_CATCH_UP_MS);
    await reloadList('load-2');
    await expectStillClosed();
    selection.set({ ...ALL_ITEMS, order: 'oldest' });
    await reloadList('load-3');
    selection.set(ALL_ITEMS);
    await reloadList('load-4');
    await expectStillClosed();
    selection.set({ kind: 'all', unread: true });
    await reloadList('load-5');
    await expectStillClosed();
  });

  it.each<[string, Selection]>([
    ['a feed', { kind: 'subscription', id: 7, unread: false }],
    ['a list that never offers', { kind: 'trending', window: 'day' }],
  ])('offers again once the reader comes back from %s', async (_list, elsewhere) => {
    await settle();
    await moveMark();
    watch.dismiss();

    selection.set(elsewhere);
    await reloadList('load-2');
    selection.set(ALL_ITEMS);
    await reloadList('load-3');
    expect(readPage).toHaveBeenCalledTimes(1);

    await moveMark();
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('offers in another list of the same kind after one was closed', async () => {
    selection.set({ kind: 'subscription', id: 7, unread: false });
    await settle();
    await moveMark();
    watch.dismiss();

    selection.set({ kind: 'subscription', id: 8, unread: false });
    await reloadList('load-2');
    await moveMark();

    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('is cleared by a reload of the list', async () => {
    await settle();
    await moveMark();
    expect(watch.pending()).not.toBeNull();

    await reloadList('load-2');

    expect(watch.pending()).toBeNull();
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('shows no count of the list before while the first read after a load is out', async () => {
    await settle();
    await moveMark();
    expect(watch.pending()).not.toBeNull();

    await reloadList('load-2');
    readPage.mockReturnValue(new Subject<ListPage>());
    await moveMark();

    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toBeNull();
  });

  it('drops a read the reader left behind', async () => {
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);
    await settle();
    await moveMark();
    expect(answer.observed).toBe(true);

    selection.set({ kind: 'favorites' });
    await reloadList('load-2');
    answer.next(pageOf(7, 6, 5));
    await settle();

    expect(watch.pending()).toBeNull();
  });

  it('drops a read when the list loads again within the same second', async () => {
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);
    await settle();
    await moveMark();
    expect(answer.observed).toBe(true);

    loading.set(true);
    await settle();
    answer.next(pageOf(7, 6, 5));
    await settle();

    expect(watch.pending()).toBeNull();
  });

  describe('a failed page read', () => {
    const failedRead = throwError(() => new Error('gateway'));

    it('keeps the count when the second read fails', async () => {
      await settle();
      await moveMark();
      expect(watch.pending()).toEqual({ count: 2, more: false });

      readPage.mockReturnValue(failedRead);
      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('reads again after 90 s when the first read failed', async () => {
      readPage.mockReturnValueOnce(failedRead);
      await settle();
      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(1);
      expect(watch.pending()).toBeNull();

      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('keeps the count when the read after a further change fails', async () => {
      await settle();
      await moveMark();
      expect(watch.pending()).toEqual({ count: 2, more: false });

      readPage.mockReturnValueOnce(failedRead);
      await moveMark();

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('shows nothing when both reads fail, and reads again on the next change', async () => {
      await settle();
      await moveMark();
      expect(watch.pending()).not.toBeNull();

      readPage.mockReturnValue(failedRead);
      await moveMark();
      await elapse(LIST_CACHE_CATCH_UP_MS);
      expect(readPage).toHaveBeenCalledTimes(3);
      expect(watch.pending()).toBeNull();

      readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
      await moveMark();
      expect(readPage).toHaveBeenCalledTimes(4);
      expect(watch.pending()).toEqual({ count: 3, more: false });
    });
  });
});
