import { signal } from '@angular/core';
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
import { ContentChangeMarker } from '../state/content-change-marker';
import { ListItem } from '../state/list-item';
import { ListPage } from '../state/list-page';
import { RefreshService } from '../state/refresh.service';
import { NewPostsWatch } from './new-posts-watch.service';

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
  const listsVersion = signal<string | null>('A');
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
    await new Promise((resolve) => setTimeout(resolve));
    TestBed.tick();
  }

  function moveMarker(version: string): Promise<void> {
    listsVersion.set(version);
    return settle();
  }

  function reloadList(at: string): Promise<void> {
    loadedAt.set(at);
    return settle();
  }

  async function expectNoReadUntil(lift: () => void): Promise<void> {
    await settle();
    await moveMarker('B');
    expect(readPage).not.toHaveBeenCalled();
    expect(watch.pending()).toBeNull();

    lift();
    await settle();
    expect(readPage).toHaveBeenCalledTimes(1);
  }

  beforeEach(async () => {
    setVisibility('visible');
    selection.set(ALL_ITEMS);
    items.set(rows(5, 4));
    loading.set(false);
    loadedAt.set('load-1');
    listsVersion.set('A');
    refreshing.set(false);
    offline.set(false);
    preferencesReady.set(true);
    readPage = jest.fn<Observable<ListPage>, [EntryQuery]>(() => of(pageOf(7, 6, 5)));
    TestBed.configureTestingModule({
      providers: [
        NewPostsWatch,
        ...provideRouteListForTest({ items, loading, loadedAt }, selection),
        ...provideConnectivityForTest(offline),
        { provide: ContentChangeMarker, useValue: { listsVersion } },
        { provide: ReaderApi, useValue: { entries: readPage } },
        { provide: RefreshService, useValue: { running: refreshing } },
        { provide: ListPreferences, useValue: { ready: preferencesReady } },
      ],
    });
    watch = TestBed.inject(NewPostsWatch);
  });

  afterEach(() => setVisibility('visible'));

  it('reads nothing while the marker stands where the list loaded', async () => {
    await settle();

    expect(readPage).not.toHaveBeenCalled();
    expect(watch.pending()).toBeNull();
  });

  it('counts the rows the list lacks once the marker moved', async () => {
    await settle();
    await moveMarker('B');

    expect(watch.pending()).toEqual({ count: 2, more: false });
    expect(readPage).toHaveBeenCalledTimes(1);
    expect(readPage).toHaveBeenCalledWith(queryFromSelection(selection()));
  });

  it('takes the first version read after a load as its baseline', async () => {
    listsVersion.set(null);
    await settle();

    await moveMarker('A');
    expect(readPage).not.toHaveBeenCalled();

    await moveMarker('B');
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('never reads while the marker stays unreadable', async () => {
    listsVersion.set(null);
    await settle();
    await reloadList('load-2');

    expect(readPage).not.toHaveBeenCalled();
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

    it('while the list loads', async () => {
      loading.set(true);
      await expectNoReadUntil(() => loading.set(false));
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

  it('keeps the version of the load while the tab is hidden', async () => {
    await settle();
    setVisibility('hidden');
    listsVersion.set('B');
    await reloadList('load-2');
    await moveMarker('C');
    expect(readPage).not.toHaveBeenCalled();

    setVisibility('visible');
    await settle();

    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('does not read again when a shown row changes', async () => {
    await settle();
    await moveMarker('B');
    const pending = watch.pending();

    items.set(rows(5, 4));
    await settle();

    expect(readPage).toHaveBeenCalledTimes(1);
    expect(pending).toEqual({ count: 2, more: false });
    expect(watch.pending()).toBe(pending);
  });

  it('reads again when the marker moves again', async () => {
    await settle();
    await moveMarker('B');

    readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
    await moveMarker('C');

    expect(watch.pending()).toEqual({ count: 3, more: false });
  });

  it('keeps the count while a newer read is out', async () => {
    await settle();
    await moveMarker('B');
    expect(watch.pending()).toEqual({ count: 2, more: false });
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);

    await moveMarker('C');
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toEqual({ count: 2, more: false });

    answer.next(pageOf(8, 7, 6, 5));
    await settle();
    expect(watch.pending()).toEqual({ count: 3, more: false });
  });

  it('stays closed until a newer post arrives', async () => {
    await settle();
    await moveMarker('B');
    expect(watch.pending()).not.toBeNull();

    watch.dismiss();
    expect(watch.pending()).toBeNull();

    await moveMarker('C');
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toBeNull();

    readPage.mockReturnValue(of(pageOf(8, 7, 6, 5)));
    await moveMarker('D');
    expect(watch.pending()).toEqual({ count: 3, more: false });
  });

  it('forgets that it was closed once the list loads again', async () => {
    await settle();
    await moveMarker('B');
    watch.dismiss();

    await reloadList('load-2');
    await moveMarker('C');

    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('is cleared by a reload of the list', async () => {
    await settle();
    await moveMarker('B');
    expect(watch.pending()).not.toBeNull();

    await reloadList('load-2');

    expect(watch.pending()).toBeNull();
    expect(readPage).toHaveBeenCalledTimes(1);
  });

  it('shows no count of the list before while the first read after a load is out', async () => {
    await settle();
    await moveMarker('B');
    expect(watch.pending()).not.toBeNull();

    await reloadList('load-2');
    readPage.mockReturnValue(new Subject<ListPage>());
    await moveMarker('C');

    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toBeNull();
  });

  it('drops a read the reader left behind', async () => {
    const answer = new Subject<ListPage>();
    readPage.mockReturnValue(answer);
    await settle();
    await moveMarker('B');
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
    await moveMarker('B');
    expect(answer.observed).toBe(true);

    loading.set(true);
    await settle();
    answer.next(pageOf(7, 6, 5));
    await settle();

    expect(watch.pending()).toBeNull();
  });

  it('shows nothing for a failed read, and reads again on the next move', async () => {
    readPage.mockReturnValue(throwError(() => new Error('gateway')));
    await settle();
    await moveMarker('B');
    expect(readPage).toHaveBeenCalledTimes(1);
    expect(watch.pending()).toBeNull();

    readPage.mockReturnValue(of(pageOf(7, 6, 5)));
    await moveMarker('C');
    expect(readPage).toHaveBeenCalledTimes(2);
    expect(watch.pending()).toEqual({ count: 2, more: false });
  });

  it('drops the count when a newer read fails', async () => {
    await settle();
    await moveMarker('B');
    expect(watch.pending()).not.toBeNull();

    readPage.mockReturnValue(throwError(() => new Error('gateway')));
    await moveMarker('C');

    expect(watch.pending()).toBeNull();
  });
});
