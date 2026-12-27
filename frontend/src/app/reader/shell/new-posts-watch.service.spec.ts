import { NgZone, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Observable, Subject, of, throwError } from 'rxjs';
import { provideConnectivityForTest } from '../../../testing/connectivity-testing';
import { anEntry } from '../../../testing/entry-testing';
import { provideRouteListForTest } from '../../../testing/list-context-testing';
import { ListPreferences } from '../list/list-preferences.service';
import { EntryQuery } from '../models';
import { queryFromSelection } from '../query/entry-query';
import { Selection } from '../query/query';
import { ReaderApi } from '../reader-api';
import { ListItem } from '../state/list-item';
import { ListPage } from '../state/list-page';
import { RefreshService } from '../state/refresh.service';
import { ListHeading } from './list-heading.service';
import { LIST_CACHE_CATCH_UP_MS, NewPostsWatch } from './new-posts-watch.service';

const ALL_ITEMS: Selection = { kind: 'all', unread: false };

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
  const entryTotal = signal(57);
  const refreshing = signal(false);
  const offline = signal(false);
  const preferencesReady = signal(true);
  let readPage: jest.Mock<Observable<ListPage>, [EntryQuery]>;
  let watch: NewPostsWatch;

  function setVisibility(state: DocumentVisibilityState): void {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state });
    document.dispatchEvent(new Event('visibilitychange'));
  }

  /** Runs the effects, then lets a read that answered at once land: a resource takes its answer in a microtask. */
  async function settle(): Promise<void> {
    TestBed.tick();
    await jest.advanceTimersByTimeAsync(0);
    TestBed.tick();
  }

  function changeTotal(to = entryTotal() + 1): Promise<void> {
    entryTotal.set(to);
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
    await changeTotal();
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
    entryTotal.set(57);
    refreshing.set(false);
    offline.set(false);
    preferencesReady.set(true);
    readPage = jest.fn<Observable<ListPage>, [EntryQuery]>(() => of(pageOf(7, 6, 5)));
    TestBed.configureTestingModule({
      providers: [
        NewPostsWatch,
        ...provideRouteListForTest({ items, loading, loadedAt }, selection),
        ...provideConnectivityForTest(offline),
        { provide: ListHeading, useValue: { entryTotal } },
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

  it('reads nothing while the total stands', async () => {
    await settle();
    await elapse(LIST_CACHE_CATCH_UP_MS);

    expect(readPage).not.toHaveBeenCalled();
    expect(watch.pending()).toBeNull();
  });

  it('counts the rows the list lacks once the total changed', async () => {
    await settle();
    await changeTotal();

    expect(watch.pending()).toEqual({ count: 2, more: false });
    expect(readPage).toHaveBeenCalledTimes(1);
    expect(readPage).toHaveBeenCalledWith(queryFromSelection(selection()));
  });

  it('does not take the first counts for a change', async () => {
    entryTotal.set(0);
    await reloadList('load-2');

    await changeTotal(57);
    expect(readPage).not.toHaveBeenCalled();

    await changeTotal(58);
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('reads after a drop too', async () => {
    await settle();
    await changeTotal(40);

    expect(readPage).toHaveBeenCalledTimes(1);
    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('does not take the total of another list for a change', async () => {
    await settle();
    selection.set({ kind: 'favorites' });
    entryTotal.set(12);
    await reloadList('load-2');
    expect(readPage).not.toHaveBeenCalled();

    await changeTotal(13);
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  describe('stays quiet', () => {
    it('on a ranked list', async () => {
      selection.set({ kind: 'for-you', unread: false });
      await expectNoReadUntil(() => selection.set(ALL_ITEMS));
    });

    it('oldest first', async () => {
      selection.set({ ...ALL_ITEMS, order: 'oldest' });
      await expectNoReadUntil(() => selection.set(ALL_ITEMS));
    });

    it('on a list without rows', async () => {
      items.set([]);
      await expectNoReadUntil(() => items.set(rows(5, 4)));
    });

    it('while the list loads, whose answer holds what arrived meanwhile', async () => {
      loading.set(true);
      await settle();
      await changeTotal();
      loading.set(false);
      await settle();
      expect(readPage).not.toHaveBeenCalled();

      await changeTotal();
      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('while a refresh runs', async () => {
      refreshing.set(true);
      await expectNoReadUntil(() => refreshing.set(false));
    });

    it('in a hidden tab', async () => {
      setVisibility('hidden');
      await expectNoReadUntil(() => setVisibility('visible'));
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

  it('keeps a change made in a hidden tab', async () => {
    await settle();
    setVisibility('hidden');
    await changeTotal(58);
    await changeTotal(57);
    expect(readPage).not.toHaveBeenCalled();

    setVisibility('visible');
    await settle();

    expect(readPage).toHaveBeenCalledTimes(1);
  });

  describe('the second read, for a list cache that was late', () => {
    it('reads once more when the list cache has caught up', async () => {
      readPage.mockReturnValueOnce(of(pageOf(5, 4, 3)));
      await settle();
      await changeTotal();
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
      await changeTotal();
      expect(jest.getTimerCount()).toBe(1);

      await reloadList('load-2');
      expect(jest.getTimerCount()).toBe(0);
      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('is dropped when the tab hides', async () => {
      await settle();
      await changeTotal();

      setVisibility('hidden');
      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(1);
    });

    it('starts over on a further change', async () => {
      await settle();
      await changeTotal();
      await elapse(LIST_CACHE_CATCH_UP_MS - 1);

      await changeTotal();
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

      entryTotal.set(58);
      zone.run(() => TestBed.tick());

      expect(readPage).toHaveBeenCalledTimes(1);
      expect(zone.hasPendingMacrotasks).toBe(false);
    });

    it('asks inside the zone, so that its answer reaches the screen', async () => {
      await settle();
      await changeTotal();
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
    await changeTotal();
    const pending = watch.pending();

    items.set(rows(5, 4));
    await settle();

    expect(readPage).toHaveBeenCalledTimes(1);
    expect(pending).toEqual({ count: 2, more: false });
    expect(watch.pending()).toBe(pending);
  });

  it('reads again when the total changes again', async () => {
    await settle();
    await changeTotal();

    readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
    await changeTotal();

    expect(watch.pending()).toEqual({ count: 3, more: false });
  });

  it('keeps the count while a newer read is out', async () => {
    await settle();
    await changeTotal();
    expect(watch.pending()).toEqual({ count: 2, more: false });
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);

    await changeTotal();
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toEqual({ count: 2, more: false });

    answer.next(pageOf(8, 7, 6, 5));
    await settle();
    expect(watch.pending()).toEqual({ count: 3, more: false });
  });

  it('stays closed for as long as the list is open', async () => {
    readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
    await settle();
    await changeTotal();
    expect(watch.pending()).not.toBeNull();

    watch.dismiss();
    expect(watch.pending()).toBeNull();

    const expectStillClosed = async (): Promise<void> => {
      await changeTotal();
      await changeTotal();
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
    await changeTotal();
    watch.dismiss();

    selection.set(elsewhere);
    await reloadList('load-2');
    selection.set(ALL_ITEMS);
    await reloadList('load-3');
    expect(readPage).toHaveBeenCalledTimes(1);

    await changeTotal();
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('offers in another list of the same kind after one was closed', async () => {
    selection.set({ kind: 'subscription', id: 7, unread: false });
    await settle();
    await changeTotal();
    watch.dismiss();

    selection.set({ kind: 'subscription', id: 8, unread: false });
    await reloadList('load-2');
    await changeTotal();

    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('is cleared by a reload of the list', async () => {
    await settle();
    await changeTotal();
    expect(watch.pending()).not.toBeNull();

    await reloadList('load-2');

    expect(watch.pending()).toBeNull();
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('shows no count of the list before while the first read after a load is out', async () => {
    await settle();
    await changeTotal();
    expect(watch.pending()).not.toBeNull();

    await reloadList('load-2');
    readPage.mockReturnValue(new Subject<ListPage>());
    await changeTotal();

    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toBeNull();
  });

  it('drops a read the reader left behind', async () => {
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);
    await settle();
    await changeTotal();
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
    await changeTotal();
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
      await changeTotal();
      expect(watch.pending()).toEqual({ count: 2, more: false });

      readPage.mockReturnValue(failedRead);
      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('reads again after 90 s when the first read failed', async () => {
      readPage.mockReturnValueOnce(failedRead);
      await settle();
      await changeTotal();
      expect(readPage).toHaveBeenCalledTimes(1);
      expect(watch.pending()).toBeNull();

      await elapse(LIST_CACHE_CATCH_UP_MS);

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('keeps the count when the read after a further change fails', async () => {
      await settle();
      await changeTotal();
      expect(watch.pending()).toEqual({ count: 2, more: false });

      readPage.mockReturnValueOnce(failedRead);
      await changeTotal();

      expect(readPage).toHaveBeenCalledTimes(2);
      expect(watch.pending()).toEqual({ count: 2, more: false });
    });

    it('shows nothing when both reads fail, and reads again on the next change', async () => {
      await settle();
      await changeTotal();
      expect(watch.pending()).not.toBeNull();

      readPage.mockReturnValue(failedRead);
      await changeTotal();
      await elapse(LIST_CACHE_CATCH_UP_MS);
      expect(readPage).toHaveBeenCalledTimes(3);
      expect(watch.pending()).toBeNull();

      readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
      await changeTotal();
      expect(readPage).toHaveBeenCalledTimes(4);
      expect(watch.pending()).toEqual({ count: 3, more: false });
    });
  });
});
