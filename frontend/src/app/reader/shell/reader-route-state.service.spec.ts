import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { BehaviorSubject, Subject, of } from 'rxjs';
import { A_READER_TOKEN, aLinkCard, anEntry } from '../../../testing/entry-testing';
import { EntryBodyService } from '../article/content/entry-body.service';
import { ListPreferences } from '../list/list-preferences.service';
import { EntryDto } from '../models';
import { EntryDetailResponse } from '../state/completed-entry';
import { AccountViewContext } from '../query/account-view-context';
import { ReaderApi } from '../reader-api';
import { EntriesStore } from '../state/entries.store';
import { EntryRowCache } from '../state/entry-row-cache';
import { TrendingWindowService } from '../trending/trending-window.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { OfflineReading } from '../../offline/reading/offline-reading.service';
import { RelatedTrail, TrailStop } from '../article/related-articles/related-trail';
import { LinkReaderNavigation } from './link-reader-navigation.service';
import { ListCover } from './list-cover';
import { ReaderRouteState, UnavailableEntry } from './reader-route-state.service';

describe('ReaderRouteState', () => {
  const STORED = anEntry({ id: 514, isKept: true, title: 'Stored' });
  const DETAIL = { contentHtml: '<p>stored</p>', chapters: [], transcript: null };
  const SAVED_SUMMARY = {
    text: 'Saved.',
    source: 'reader' as const,
    model: 'Mistral Small',
    createdAt: '2026-12-12T10:00:00Z',
  };
  let detailAnswer: Subject<EntryDetailResponse>;
  let entries: {
    entries: ReturnType<typeof signal<EntryDto[]>>;
    entry: jest.Mock;
    holdUnlisted: jest.Mock;
    releaseUnlisted: jest.Mock;
    releaseUnlistedExcept: jest.Mock;
  };
  let held: Map<number, EntryDto>;
  let cover: ReturnType<typeof signal<{ context: { entries: unknown } } | null>>;
  const aStore = (store: Map<number, EntryDto>): typeof entries => ({
    entries: signal<EntryDto[]>([]),
    entry: jest.fn((id: number) => store.get(id) ?? null),
    holdUnlisted: jest.fn((entry: EntryDto) => store.set(entry.id, entry)),
    releaseUnlisted: jest.fn(() => store.clear()),
    releaseUnlistedExcept: jest.fn((ids: ReadonlySet<number>) => {
      for (const id of [...store.keys()]) if (!ids.has(id)) store.delete(id);
    }),
  });
  let chain: ReturnType<typeof signal<readonly TrailStop[]>>;
  let queryParams: BehaviorSubject<ReturnType<typeof convertToParamMap>>;
  let entryRequest: jest.Mock;
  let seed: jest.Mock;
  let findEntry: jest.Mock;
  let findBody: jest.Mock;
  const adoptState = jest.fn();
  const openedCard = jest.fn();

  const settle = () => new Promise((resolve) => setTimeout(resolve));

  beforeEach(() => {
    localStorage.setItem('sfr.jwt', 'signed.in.token');
    openedCard.mockReset().mockReturnValue(null);
    detailAnswer = new Subject();
    held = new Map();
    chain = signal<readonly TrailStop[]>([{ entry: '514-stored', link: null }]);
    queryParams = new BehaviorSubject(convertToParamMap({ entry: '514-stored' }));
    entryRequest = jest.fn(() => detailAnswer);
    entries = aStore(held);
    cover = signal(null);
    seed = jest.fn();
    findEntry = jest.fn(async (id: number) => (id === 514 ? STORED : null));
    findBody = jest.fn(async (id: number) =>
      id === 514 ? { detail: DETAIL, aiSummary: SAVED_SUMMARY } : null,
    );
    TestBed.configureTestingModule({
      providers: [
        ReaderRouteState,
        {
          provide: ActivatedRoute,
          useValue: {
            queryParamMap: queryParams,
            paramMap: new BehaviorSubject(convertToParamMap({})),
          },
        },
        { provide: Router, useValue: { navigate: jest.fn() } },
        { provide: ReaderApi, useValue: { entry: entryRequest } },
        { provide: EntryBodyService, useValue: { seed } },
        { provide: EntryRowCache, useValue: { detailStateAdopter: jest.fn(() => adoptState) } },
        { provide: RelatedTrail, useValue: { chain } },
        { provide: EntriesStore, useValue: entries },
        { provide: ListCover, useValue: { list: cover } },
        {
          provide: ListPreferences,
          useValue: {
            appliedTo: (selection: unknown) => selection,
            endSearch: jest.fn(),
            ready: signal(true),
          },
        },
        { provide: LinkReaderNavigation, useValue: { openedCard } },
        {
          provide: AccountViewContext,
          useValue: { context: signal({ trending: false, trendingWindow: '24h' }) },
        },
        { provide: TrendingWindowService, useValue: { set: jest.fn() } },
        { provide: PreferencesService, useValue: { trendingConfirmed: signal(true) } },
        { provide: OfflineReading, useValue: { findEntry, findBody } },
      ],
    });
    TestBed.inject(ReaderRouteState);
    TestBed.tick();
  });

  it('opens a deep link to a stored entry with its body when its request fails (#2830)', async () => {
    detailAnswer.error(new Error('offline'));
    await settle();

    expect(entries.holdUnlisted).toHaveBeenCalledWith(STORED, adoptState);
    expect(seed).toHaveBeenCalledWith(514, DETAIL, SAVED_SUMMARY);
  });

  it('holds nothing when the library does not hold the entry either', async () => {
    findEntry.mockResolvedValue(null);
    detailAnswer.error(new Error('offline'));
    await settle();

    expect(entries.holdUnlisted).not.toHaveBeenCalled();
    expect(seed).not.toHaveBeenCalled();
  });

  it('tells which article could not be loaded, and why', async () => {
    const failures: UnavailableEntry[] = [];
    TestBed.inject(ReaderRouteState).entryUnavailable$.subscribe((failure) =>
      failures.push(failure),
    );
    findEntry.mockResolvedValue(null);
    detailAnswer.error(
      new HttpErrorResponse({ status: 404, error: { type: 'gone', title: 'Gone', status: 404 } }),
    );
    await settle();

    expect(failures).toEqual([{ id: 514, problem: expect.objectContaining({ title: 'Gone' }) }]);
  });

  it('reports no article the library holds', async () => {
    const reported = jest.fn();
    TestBed.inject(ReaderRouteState).entryUnavailable$.subscribe(reported);
    detailAnswer.error(new HttpErrorResponse({ status: 0 }));
    await settle();

    expect(reported).not.toHaveBeenCalled();
  });

  it('finds a link’s card by the click, then on the entry beneath it, then on a listed entry', () => {
    const target = { url: 'https://news.test/story', token: A_READER_TOKEN };
    const entryWithCard = (id: number, title: string) =>
      anEntry({ id, linkCards: [aLinkCard({ url: target.url, title })] });
    const beneath = entryWithCard(1, 'Beneath');
    const routeState = TestBed.inject(ReaderRouteState);

    expect(routeState.findLinkCard(target, anEntry({ id: 3 }))).toBeNull();

    entries.entries.set([entryWithCard(2, 'Listed')]);
    expect(routeState.findLinkCard(target, null)?.title).toBe('Listed');
    expect(routeState.findLinkCard(target, beneath)?.title).toBe('Beneath');

    openedCard.mockReturnValue(aLinkCard({ url: target.url, title: 'Clicked' }));
    expect(routeState.findLinkCard(target, beneath)?.title).toBe('Clicked');
    expect(openedCard).toHaveBeenLastCalledWith(target.url);
  });

  describe('whether the search started from an article', () => {
    function searchedFromArticleWith(params: Record<string, string>): boolean {
      queryParams.next(convertToParamMap(params));
      TestBed.tick();
      return TestBed.inject(ReaderRouteState).searchedFromArticle();
    }

    it('is, for a search that remembers an article', () => {
      expect(searchedFromArticleWith({ q: 'only ', fromEntry: '12-title' })).toBe(true);
    });

    it('is, for a search that remembers a link page', () => {
      expect(searchedFromArticleWith({ q: 'only ', fromLink: 'https://ex.test/a' })).toBe(true);
    });

    it('is not, for a search typed on its own', () => {
      expect(searchedFromArticleWith({ q: 'only ' })).toBe(false);
    });

    it('is not, once the search is gone but the article it remembered is left in the URL', () => {
      expect(searchedFromArticleWith({ fromEntry: '12-title' })).toBe(false);
    });
  });

  describe('the chain of related articles', () => {
    const answer = (id: number): EntryDetailResponse =>
      ({
        entry: { ...anEntry({ id }), ...DETAIL },
        completed: {},
        aiSummary: null,
      }) as unknown as EntryDetailResponse;

    function openAt(...ids: number[]): void {
      chain.set(ids.map((id) => ({ entry: `${id}-a`, link: null })));
      queryParams.next(convertToParamMap({ entry: `${ids.at(-1)}-a` }));
      TestBed.tick();
    }

    it('asks nothing for the article back returns to', () => {
      entryRequest.mockImplementation((id: number) => of(answer(id)));

      openAt(7);
      openAt(7, 8);
      openAt(7);

      expect(entryRequest.mock.calls.filter(([id]) => id === 7)).toHaveLength(1);
      expect(entries.entry(7)).not.toBeNull();
    });

    it('drops the chain once another article opens', () => {
      entryRequest.mockImplementation((id: number) => of(answer(id)));
      openAt(7);
      openAt(7, 8);
      expect(entries.entry(7)).not.toBeNull();
      expect(entries.entry(8)).not.toBeNull();

      openAt(9);

      expect(entries.entry(7)).toBeNull();
      expect(entries.entry(8)).toBeNull();
    });

    it('releases an article that left the chain while the open one stays', () => {
      entryRequest.mockImplementation((id: number) => of(answer(id)));
      openAt(7);
      openAt(7, 8);

      chain.set([{ entry: '8-a', link: null }]);
      TestBed.tick();

      expect(entries.entry(7)).toBeNull();
      expect(entries.entry(8)).not.toBeNull();
    });

    it('sends no second request for an article whose answer is still on the wire', () => {
      entryRequest.mockImplementation(() => detailAnswer);
      openAt(7);
      chain.set([
        { entry: '7-a', link: null },
        { entry: '8-a', link: null },
      ]);
      TestBed.tick();
      chain.set([{ entry: '7-a', link: null }]);
      TestBed.tick();

      expect(entryRequest.mock.calls.filter(([id]) => id === 7)).toHaveLength(1);
    });

    it('holds the slow answer of a chain article that is no longer the open one', () => {
      const slow = new Subject<EntryDetailResponse>();
      entryRequest.mockImplementation((id: number) => (id === 7 ? slow : of(answer(id))));
      openAt(7);
      openAt(7, 8);

      slow.next(answer(7));

      expect(entries.entry(7)).not.toBeNull();
    });

    it('asks again for the open article when the list cover switches to another store', () => {
      const slow = new Subject<EntryDetailResponse>();
      const layerHeld = new Map<number, EntryDto>();
      const layer = aStore(layerHeld);
      entryRequest.mockImplementation(() => slow);
      openAt(7);

      cover.set({ context: { entries: layer } });
      TestBed.tick();
      slow.next(answer(7));

      expect(entryRequest.mock.calls.filter(([id]) => id === 7)).toHaveLength(2);
      expect(layerHeld.has(7)).toBe(true);
    });

    it('loads an article ahead of the route that opens it, which then asks for nothing', () => {
      entryRequest.mockImplementation((id: number) => of(answer(id)));
      const loaded = jest.fn();

      TestBed.inject(ReaderRouteState).holdEntry(7).subscribe(loaded);

      expect(loaded).toHaveBeenCalledWith(7);
      expect(entries.entry(7)).not.toBeNull();
      expect(seed).toHaveBeenCalledWith(7, expect.anything(), answer(7).aiSummary);
      entryRequest.mockClear();
      openAt(7);
      expect(entryRequest).not.toHaveBeenCalled();
    });

    it('drops the slow answer of an article that is not in the chain', () => {
      const slow = new Subject<EntryDetailResponse>();
      entryRequest.mockImplementation((id: number) => (id === 7 ? slow : of(answer(id))));
      openAt(7);
      openAt(9);

      slow.next(answer(7));

      expect(entries.entry(7)).toBeNull();
    });
  });
});
