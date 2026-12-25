import { TestBed } from '@angular/core/testing';
import { DestroyRef, Signal, inject, signal } from '@angular/core';
import { Router, provideRouter } from '@angular/router';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { EMPTY, Observable, Subject, of, throwError } from 'rxjs';
import { EntryStateActions } from './entry-state-actions.service';
import { EntriesStore, StateSaveOutcome } from '../state/entries.store';
import { ListContext } from '../state/list-context';
import { EntryRowCache, ActOutcome } from '../state/entry-row-cache';
import { pickEntryState } from '../state/entry-state';
import { EntrySocialActs } from '../state/entry-social-acts';
import { ReaderApi } from '../reader-api';
import { SocialPostApi } from '../social-post-api';
import { Selection } from '../query/query';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { ReadingCounts } from '../state/reading-counts.service';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { StoryUnreadStore } from '../state/story-unread.store';
import { TrendingUnreadStore } from '../trending/trending-unread.store';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { LabelsStore, UnreadMove } from '../labels/labels.store';
import { LabelPill } from '../labels/labels.models';
import { aLabelTally, labelTallies } from '../../../testing/label-testing';
import { PageArticleSwap } from './page-article-swap.service';
import { ReaderRouteState } from './reader-route-state.service';
import { ToastService } from '../../shared/toast/toast.service';
import { EntryDto, EntryStatePatch } from '../models';
import { aStoryArticle, anEntry } from '../../../testing/entry-testing';
import { VoteValue } from '../vote-pill/vote';
import { ArticlePostActions } from '../article/post-actions/article-post-actions.service';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { RemovedPosts } from '../removed-posts.service';
import { TestListContext, provideRouteListForTest } from '../../../testing/list-context-testing';
import { ListCover } from './list-cover';
import type { ListHeading } from './list-heading.service';
import { Mark } from '../state/marks';
import { SIDEBAR_RELOAD_INTERVAL_MS } from '../state/sidebar-freshness';
import { Problem } from '../../core/problem';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';

const aProblem: Problem = { title: 'Nope', status: 500, type: 'about:blank' };
const work: LabelPill = { id: 3, name: 'Work', color: null, icon: null };
const home: LabelPill = { id: 4, name: 'Home', color: null, icon: null };

interface Collaborators {
  entries: object;
  subscriptions: object;
  routeState: object;
  savedSearches?: object;
  followedStories?: object;
  storyUnread?: object;
  toast?: object;
  rows?: object;
  socialActs?: object;
  labels?: object;
  api?: object;
}

/** The list on screen lists what the route names; a spec's route state gives its selection. */
function selectionOf(routeState: object): Signal<Selection> {
  const selection = (routeState as { selection?: () => Selection }).selection;
  return (selection ?? (() => ({ kind: 'all', unread: false }))) as Signal<Selection>;
}

const unreadMove: UnreadMove = { onSaved: () => undefined, onFailed: () => undefined };
const badge = stubTrendingCount();
const reloadReadingCounts = jest.fn();
const reloadCountsWithLabels = jest.fn();
const readingCounts = { reload: reloadReadingCounts, reloadWithLabels: reloadCountsWithLabels };
beforeEach(() => {
  jest.mocked(badge.load).mockClear();
  reloadReadingCounts.mockClear();
  reloadCountsWithLabels.mockClear();
});

function createActions(collaborators: Collaborators): EntryStateActions {
  TestBed.configureTestingModule({
    imports: [provideTranslocoTesting()],
    providers: [
      EntryStateActions,
      collaborators.rows === undefined
        ? EntryRowCache
        : { provide: EntryRowCache, useValue: collaborators.rows },
      { provide: EntrySocialActs, useValue: collaborators.socialActs ?? {} },
      { provide: ReaderApi, useValue: collaborators.api ?? {} },
      {
        provide: LabelsStore,
        useValue: {
          reload: jest.fn(),
          reloadIfStale: jest.fn(),
          moveUnread: () => unreadMove,
          removed$: EMPTY,
          ...collaborators.labels,
        },
      },
      provideRouter([]),
      ...provideRouteListForTest(collaborators.entries, selectionOf(collaborators.routeState)),
      { provide: SubscriptionsStore, useValue: collaborators.subscriptions },
      provideTrendingCountStub(badge),
      { provide: ReadingCounts, useValue: readingCounts },
      { provide: SavedSearchesStore, useValue: collaborators.savedSearches ?? {} },
      {
        provide: FollowedStoriesStore,
        useValue: collaborators.followedStories ?? { recountUnread: jest.fn() },
      },
      { provide: TrendingUnreadStore, useValue: { recountUnread: jest.fn() } },
      {
        provide: StoryUnreadStore,
        useValue: collaborators.storyUnread ?? {
          markEntriesRead: jest.fn(),
          markEntriesReadConfirmed: jest.fn(),
          confirmEntriesRead: jest.fn(),
          markEntryUnread: jest.fn(),
        },
      },
      { provide: ReaderRouteState, useValue: collaborators.routeState },
      { provide: PageArticleSwap, useValue: { showPageOf } },
      { provide: ToastService, useValue: collaborators.toast ?? { show: jest.fn() } },
      { provide: ArticlePostActions, useValue: {} },
    ],
  });
  return TestBed.inject(EntryStateActions);
}

const showPageOf = jest.fn<void, [EntryDto, () => void]>();

describe('EntryStateActions liking (#1600)', () => {
  const setLiked = jest.fn<Observable<void>, [EntryDto, boolean, ActOutcome]>(() => EMPTY);
  const bumpCount = jest.fn();
  const showProblem = jest.fn();
  const selection = signal<Selection>({ kind: 'all', unread: false });
  let actions: EntryStateActions;

  const outcome = (call = 0): ActOutcome => setLiked.mock.calls[call][2];
  const isLeaving = (id: number) => TestBed.inject(ListContext).leavingIds().has(id);
  const problem = {
    type: 'social_post_not_found',
    title: 'Post no longer available',
    status: 404,
    detail: 'The post is no longer on Mastodon.',
  };

  beforeEach(() => {
    setLiked.mockClear();
    bumpCount.mockReset();
    showProblem.mockReset();
    selection.set({ kind: 'all', unread: false });
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: ReaderApi, useValue: {} },
        EntryStateActions,
        provideRouter([]),
        ...provideRouteListForTest({}, selection),
        { provide: EntryRowCache, useValue: {} },
        { provide: EntrySocialActs, useValue: { setLiked } },
        { provide: SubscriptionsStore, useValue: { bumpCount } },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: LabelsStore, useValue: { removed$: EMPTY } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId: signal(null), openEntry: signal(null) },
        },
        { provide: ToastService, useValue: { showProblem } },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    actions = TestBed.inject(EntryStateActions);
  });

  it('likes an unliked post and unlikes a liked one', () => {
    const unliked = anEntry({
      social: { network: 'bluesky', isLiked: false, canLike: true, isOwn: false },
    });
    const liked = anEntry({
      social: { network: 'bluesky', isLiked: true, canLike: true, isOwn: false },
    });

    actions.like(unliked);
    actions.like(liked);

    expect(setLiked.mock.calls.map(([entry, isLiked]) => [entry, isLiked])).toEqual([
      [unliked, true],
      [liked, false],
    ]);
  });

  it('toasts the problem when the like fails', () => {
    actions.like(
      anEntry({
        social: { network: 'mastodon', isLiked: false, canLike: true, isOwn: false },
      }),
    );

    outcome().onFailed(problem);

    expect(showProblem).toHaveBeenCalledWith(problem);
  });

  it('counts a like up and an unlike down once each goes out', () => {
    actions.like(anEntry({ id: 1, isLiked: false }));
    actions.like(anEntry({ id: 2, isLiked: true }));
    expect(bumpCount).not.toHaveBeenCalled();

    outcome(0).onStarted?.();
    outcome(1).onStarted?.();

    expect(bumpCount.mock.calls).toEqual([
      ['liked', 1],
      ['liked', -1],
    ]);
  });

  it('counts a network like of a locally liked entry nothing, and its unlike out once (#2587)', () => {
    const network = { network: 'bluesky' as const, canLike: true, isOwn: false };
    actions.like(anEntry({ id: 1, isLiked: true, social: { ...network, isLiked: false } }));
    actions.like(anEntry({ id: 2, isLiked: true, social: { ...network, isLiked: true } }));

    outcome(0).onStarted?.();
    outcome(1).onStarted?.();

    expect(bumpCount.mock.calls).toEqual([['liked', -1]]);
  });

  it('takes the count back when the like fails', () => {
    actions.like(anEntry({ id: 1, isLiked: false }));

    outcome().onStarted?.();
    outcome().onFailed(problem);

    expect(bumpCount.mock.calls).toEqual([
      ['liked', 1],
      ['liked', -1],
    ]);
  });

  it('leaves the Liked list when unliked there and comes back when that fails', () => {
    selection.set({ kind: 'liked' });
    actions.like(anEntry({ id: 9, isLiked: true }));

    outcome().onStarted?.();
    expect(isLeaving(9)).toBe(true);

    outcome().onFailed(problem);
    expect(isLeaving(9)).toBe(false);
  });

  it('stays in any other list when unliked', () => {
    actions.like(anEntry({ id: 9, isLiked: true }));

    outcome().onStarted?.();

    expect(isLeaving(9)).toBe(false);
  });
});

describe('EntryStateActions opening', () => {
  it('drops a standalone link card when an entry is opened from the list', () => {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: ReaderApi, useValue: {} },
        EntryStateActions,
        { provide: EntryRowCache, useValue: {} },
        { provide: EntrySocialActs, useValue: {} },
        provideRouter([]),
        ...provideRouteListForTest({}),
        { provide: SubscriptionsStore, useValue: {} },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: LabelsStore, useValue: { removed$: EMPTY } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId: signal(null), openEntry: signal(null) },
        },
        { provide: ToastService, useValue: {} },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

    TestBed.inject(EntryStateActions).open(anEntry({ id: 514, title: 'Some Title' }));

    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { entry: '514-some-title', link: null } }),
    );
  });
});

describe('EntryStateActions reading counts (#1679)', () => {
  const followedStories = { recountUnread: jest.fn() };
  const storyUnread = {
    markEntriesRead: jest.fn(),
    markEntriesReadConfirmed: jest.fn(),
    confirmEntriesRead: jest.fn(),
    markEntryUnread: jest.fn(),
  };
  const markArticleRead = jest.fn();
  const markArticleUnread = jest.fn();
  const setState = jest.fn<void, [number, EntryStatePatch, StateSaveOutcome?]>();
  const openEntryId = signal<number | null>(null);
  const openEntry = signal<EntryDto | null>(null);
  let actions: EntryStateActions;

  beforeEach(() => {
    markArticleRead.mockReset();
    markArticleUnread.mockReset();
    setState.mockReset();
    setState.mockImplementation((_id, _patch, outcome) => outcome?.onStarted?.());
    openEntryId.set(null);
    openEntry.set(null);
    actions = createActions({
      entries: { setState },
      subscriptions: {
        bumpCount: jest.fn(),
        markArticleRead,
        markArticleUnread,
      },
      savedSearches: { markEntryRead: jest.fn(), markEntryUnread: jest.fn() },
      followedStories,
      storyUnread,
      routeState: { openEntryId, openEntry, selection: () => ({ kind: 'all' }) },
    });
  });

  const outcome = (call = 0): StateSaveOutcome => setState.mock.calls[call][2] ?? {};

  it('takes a read entry out of every story’s unread count, and a failed save puts it back (#2982, #3118)', () => {
    actions.toggleRead(anEntry({ id: 41 }));

    expect(storyUnread.markEntriesRead).toHaveBeenCalledWith([41]);
    expect(storyUnread.markEntryUnread).not.toHaveBeenCalled();
    outcome().onFailed?.(aProblem);
    expect(storyUnread.markEntryUnread).toHaveBeenCalledWith(41);
  });

  it('confirms the read only once it is saved, so a load sent meanwhile cannot hand it back (#3118)', () => {
    actions.toggleRead(anEntry({ id: 41 }));

    expect(storyUnread.confirmEntriesRead).not.toHaveBeenCalled();
    outcome().onSaved?.();
    expect(storyUnread.confirmEntriesRead).toHaveBeenCalledWith([41]);
  });

  it('recounts the Trending cards’ unread counts once the read is saved (#3104)', () => {
    const trendingUnread = TestBed.inject(TrendingUnreadStore);

    actions.toggleRead(anEntry({ id: 41 }));

    expect(trendingUnread.recountUnread).not.toHaveBeenCalled();
    outcome().onSaved?.();
    expect(trendingUnread.recountUnread).toHaveBeenCalledTimes(1);
  });

  it('recounts the followed stories once the read is saved, for a copy they hold (#2982)', () => {
    followedStories.recountUnread.mockClear();
    actions.toggleRead(anEntry({ id: 41 }));
    expect(followedStories.recountUnread).not.toHaveBeenCalled();

    outcome().onSaved?.();

    expect(followedStories.recountUnread).toHaveBeenCalledTimes(1);
  });

  it('ticking an unread entry reads the article, and a failed save puts it back', () => {
    const entry = anEntry();

    actions.toggleRead(entry);

    expect(markArticleRead).toHaveBeenCalledWith(entry);
    expect(markArticleUnread).not.toHaveBeenCalled();
    outcome().onFailed?.(aProblem);
    expect(markArticleUnread).toHaveBeenCalledWith(entry);
    expect(reloadReadingCounts).not.toHaveBeenCalled();
  });

  it('opening an unread entry reads the article, and a failed save puts it back', () => {
    const entry = anEntry();

    openEntry.set(entry);
    openEntryId.set(entry.id);
    TestBed.tick();

    expect(markArticleRead).toHaveBeenCalledWith(entry);
    expect(markArticleUnread).not.toHaveBeenCalled();
    outcome().onFailed?.(aProblem);
    expect(markArticleUnread).toHaveBeenCalledWith(entry);
    expect(reloadReadingCounts).not.toHaveBeenCalled();
  });

  it('recounts the scope totals but leaves the Trending badge alone once a view is saved (#3075)', () => {
    actions.toggleRead(anEntry({ id: 1 }));
    outcome().onSaved?.();
    expect(reloadReadingCounts).toHaveBeenCalledTimes(1);

    const opened = anEntry({ id: 2 });
    openEntry.set(opened);
    openEntryId.set(opened.id);
    TestBed.tick();
    outcome(1).onSaved?.();

    expect(reloadReadingCounts).toHaveBeenCalledTimes(2);
    expect(badge.load).not.toHaveBeenCalled();
  });

  it('reads and recounts when following the original link reads the entry, but not for a hidden one', () => {
    actions.openOriginal(anEntry({ id: 1 }));
    outcome().onSaved?.();
    actions.openOriginal(anEntry({ id: 2, isHidden: true }));
    outcome(1).onSaved?.();

    expect(markArticleRead).toHaveBeenCalledTimes(1);
    expect(reloadReadingCounts).toHaveBeenCalledTimes(1);
  });

  it('does not recount when un-ticking, which reads nothing', () => {
    actions.toggleRead(anEntry({ isViewed: true }));
    outcome().onSaved?.();

    expect(reloadReadingCounts).not.toHaveBeenCalled();
    expect(badge.load).not.toHaveBeenCalled();
  });
});

describe('EntryStateActions on a saved post deleted with its last flag (#2756)', () => {
  const setState = jest.fn<void, [number, EntryStatePatch, StateSaveOutcome?]>();
  let actions: EntryStateActions;

  const openEntryId = signal<number | null>(null);

  beforeEach(() => {
    openEntryId.set(null);
    showPageOf.mockReset();
    setState.mockReset();
    actions = createActions({
      entries: { setState },
      subscriptions: { bumpCount: jest.fn() },
      labels: { reload: jest.fn() },
      routeState: {
        openEntryId,
        openEntry: signal(null),
        selection: () => ({ kind: 'all' }),
      },
    });
  });

  it.each([
    ['unkeeping', (entry: EntryDto) => actions.keep(entry)],
    ['unfavouriting', (entry: EntryDto) => actions.favorite(entry)],
    ['unsharing', (entry: EntryDto) => actions.unshare(entry)],
  ])('%s lets the row leave and recounts once the server deleted it', (_, act) => {
    act(anEntry({ id: 7, isKept: true, isFavorite: true, isShared: true }));
    setState.mock.calls[0][2]?.onDeleted?.();

    expect(TestBed.inject(ListContext).leavingIds().has(7)).toBe(true);
    expect(reloadReadingCounts).toHaveBeenCalled();
    expect(showPageOf).not.toHaveBeenCalled();
  });

  it('keeps the open article readable as its page once the server deleted it (#3000)', () => {
    const entry = anEntry({ id: 7, isKept: true });
    openEntryId.set(7);
    actions.keep(entry);

    setState.mock.calls[0][2]?.onDeleted?.();

    expect(showPageOf).toHaveBeenCalledWith(entry, expect.any(Function));
    expect(TestBed.inject(ListContext).leavingIds().has(7)).toBe(true);
    expect(reloadReadingCounts).toHaveBeenCalled();
  });
});

describe("EntryStateActions reading a row's folded shares with it (#2698)", () => {
  const markEntriesRead = jest.fn<Observable<void>, [number[]]>(() => of(undefined));
  const markHiddenLocally = jest.fn();
  const showProblem = jest.fn();
  const setState = jest.fn<void, [number, EntryStatePatch, StateSaveOutcome?]>();
  const openEntryId = signal<number | null>(null);
  const openEntry = signal<EntryDto | null>(null);
  let actions: EntryStateActions;

  const unreadShare = anEntry({ id: 7 });
  const readShare = anEntry({ id: 8, isHidden: true });
  const storyUnread = {
    markEntriesRead: jest.fn(),
    markEntriesReadConfirmed: jest.fn(),
    confirmEntriesRead: jest.fn(),
    markEntryUnread: jest.fn(),
  };

  beforeEach(() => {
    [markEntriesRead, markHiddenLocally, showProblem, setState].forEach((spy) => spy.mockClear());
    markEntriesRead.mockImplementation(() => of(undefined));
    openEntryId.set(null);
    openEntry.set(null);
    actions = createActions({
      entries: { setState },
      subscriptions: {
        bumpCount: jest.fn(),
        markArticleRead: jest.fn(),
        markArticleUnread: jest.fn(),
      },
      savedSearches: { markEntryRead: jest.fn(), markEntryUnread: jest.fn() },
      storyUnread,
      routeState: { openEntryId, openEntry, selection: () => ({ kind: 'all' }) },
      rows: { markHiddenLocally },
      api: { markEntriesRead },
      toast: { showProblem },
    });
  });

  const open = (entry: EntryDto) => {
    openEntry.set(entry);
    openEntryId.set(entry.id);
    TestBed.tick();
  };
  const rowSaved = (call = 0) => setState.mock.calls[call][2]?.onSaved?.();

  it('reads the unread shares once the row is opened, then shows them read', () => {
    open(anEntry({ id: 1, foldedShares: [unreadShare, readShare] }));
    expect(markEntriesRead).not.toHaveBeenCalled();
    rowSaved();

    expect(markEntriesRead).toHaveBeenCalledTimes(1);
    expect(markEntriesRead).toHaveBeenCalledWith([7]);
    expect(markHiddenLocally).toHaveBeenCalledWith([7]);
    expect(markEntriesRead.mock.invocationCallOrder[0]).toBeLessThan(
      markHiddenLocally.mock.invocationCallOrder[0],
    );
    expect(reloadReadingCounts).toHaveBeenCalled();
    expect(TestBed.inject(FollowedStoriesStore).recountUnread).toHaveBeenCalledTimes(2);
  });

  it('reading folded shares lowers the story counts', () => {
    actions.toggleRead(anEntry({ id: 1, foldedShares: [unreadShare] }));
    rowSaved();

    expect(storyUnread.markEntriesReadConfirmed).toHaveBeenCalledWith([7]);
  });

  it('recounts the Trending cards once the shares it read are saved (#3104)', () => {
    open(anEntry({ id: 1, foldedShares: [unreadShare] }));
    rowSaved();

    expect(TestBed.inject(TrendingUnreadStore).recountUnread).toHaveBeenCalledTimes(2);
  });

  it('reads the unread shares when the row is ticked read', () => {
    actions.toggleRead(anEntry({ id: 1, foldedShares: [unreadShare] }));
    rowSaved();

    expect(markEntriesRead).toHaveBeenCalledWith([7]);
  });

  it('leaves the shares unread when the row fails to save', () => {
    actions.toggleRead(anEntry({ id: 1, foldedShares: [unreadShare] }));
    setState.mock.calls[0][2]?.onFailed?.(aProblem);

    expect(markEntriesRead).not.toHaveBeenCalled();
  });

  it('asks nothing for a row without shares, or whose shares are all read', () => {
    open(anEntry({ id: 1 }));
    actions.toggleRead(anEntry({ id: 2, foldedShares: [readShare] }));
    rowSaved(0);
    rowSaved(1);

    expect(markEntriesRead).not.toHaveBeenCalled();
    expect(markHiddenLocally).not.toHaveBeenCalled();
  });

  it('leaves the shares as they are when the row is marked unread', () => {
    actions.toggleRead(
      anEntry({ id: 1, isViewed: true, isHidden: true, foldedShares: [unreadShare] }),
    );
    rowSaved();

    expect(markEntriesRead).not.toHaveBeenCalled();
  });

  it("leaves a Trending article's sharers unread when it opens", () => {
    open(aStoryArticle({ id: 1, shares: [unreadShare] }));
    rowSaved();

    expect(markEntriesRead).not.toHaveBeenCalled();
    expect(markHiddenLocally).not.toHaveBeenCalled();
  });

  it('toasts the problem and shows nothing read when reading the shares fails', () => {
    markEntriesRead.mockImplementation(() =>
      throwError(() => new HttpErrorResponse({ status: 500 })),
    );

    actions.toggleRead(anEntry({ id: 1, foldedShares: [unreadShare] }));
    rowSaved();

    expect(showProblem).toHaveBeenCalledWith(expect.objectContaining({ status: 500 }));
    expect(markHiddenLocally).not.toHaveBeenCalled();
  });
});

describe('EntryStateActions sharing (#2007)', () => {
  const bumpCount = jest.fn();
  const show = jest.fn();
  const setStateQuietly = jest.fn<void, [number, EntryStatePatch, StateSaveOutcome?]>();
  const setState = jest.fn();
  let actions: EntryStateActions;

  beforeEach(() => {
    bumpCount.mockReset();
    show.mockReset();
    setStateQuietly.mockReset();
    setState.mockReset();
    actions = createActions({
      entries: { setState, setStateQuietly },
      subscriptions: { bumpCount },
      routeState: {
        openEntryId: signal(null),
        openEntry: signal(null),
        selection: () => ({ kind: 'all' }),
      },
      toast: { show },
    });
  });

  it('shares an unshared entry: counts it and patches isShared', () => {
    actions.share(anEntry({ id: 7, isShared: false }));
    setStateQuietly.mock.calls[0][2]?.onStarted?.();

    expect(bumpCount).toHaveBeenCalledWith('shared', 1);
    expect(setStateQuietly).toHaveBeenCalledWith(7, { isShared: true }, expect.anything());
  });

  it('re-sharing a shared entry refreshes it without counting it twice', () => {
    actions.share(anEntry({ id: 7, isShared: true }));
    setStateQuietly.mock.calls[0][2]?.onStarted?.();

    expect(bumpCount).not.toHaveBeenCalled();
    expect(setStateQuietly).toHaveBeenCalledWith(7, { isShared: true }, expect.anything());
  });

  it('restores the count without a toast when the save of a first share fails', () => {
    actions.share(anEntry({ id: 7, isShared: false }));
    setStateQuietly.mock.calls[0][2]?.onStarted?.();

    setStateQuietly.mock.calls[0][2]?.onFailed?.(aProblem);

    expect(bumpCount).toHaveBeenLastCalledWith('shared', -1);
    expect(show).not.toHaveBeenCalled();
    expect(setState).not.toHaveBeenCalled();
  });

  it('leaves the count alone when the save of a re-share fails', () => {
    actions.share(anEntry({ id: 7, isShared: true }));
    setStateQuietly.mock.calls[0][2]?.onStarted?.();

    setStateQuietly.mock.calls[0][2]?.onFailed?.(aProblem);

    expect(bumpCount).not.toHaveBeenCalled();
  });
});

describe('EntryStateActions unsharing (#2007)', () => {
  const bumpCount = jest.fn();
  const setState = jest.fn();
  const selection = signal<{ kind: string }>({ kind: 'all' });
  let actions: EntryStateActions;

  beforeEach(() => {
    bumpCount.mockReset();
    setState.mockReset();
    selection.set({ kind: 'all' });
    actions = createActions({
      entries: { setState },
      subscriptions: { bumpCount },
      routeState: { openEntryId: signal(null), openEntry: signal(null), selection },
    });
  });

  it('uncounts the entry and clears isShared', () => {
    actions.unshare(anEntry({ id: 9, isShared: true }));
    setState.mock.calls[0][2]?.onStarted?.();

    expect(bumpCount).toHaveBeenCalledWith('shared', -1);
    expect(setState).toHaveBeenCalledWith(9, { isShared: false }, expect.anything());
    expect(TestBed.inject(ListContext).leavingIds().has(9)).toBe(false);
  });

  it('leaves the Shared list', () => {
    selection.set({ kind: 'shared' });

    actions.unshare(anEntry({ id: 9, isShared: true }));
    setState.mock.calls[0][2]?.onStarted?.();

    expect(TestBed.inject(ListContext).leavingIds().has(9)).toBe(true);
  });

  it('leaves the Shared list again on each attempt (#2066)', () => {
    selection.set({ kind: 'shared' });
    actions.unshare(anEntry({ id: 9, isShared: true }));
    const outcome = setState.mock.calls[0][2];

    outcome?.onStarted?.();
    outcome?.onFailed?.();
    outcome?.onStarted?.();

    expect(TestBed.inject(ListContext).leavingIds().has(9)).toBe(true);
  });

  it('restores the count and the row when the save fails', () => {
    selection.set({ kind: 'shared' });
    actions.unshare(anEntry({ id: 9, isShared: true }));
    setState.mock.calls[0][2]?.onStarted?.();

    setState.mock.calls[0][2]?.onFailed?.();

    expect(bumpCount).toHaveBeenLastCalledWith('shared', 1);
    expect(TestBed.inject(ListContext).leavingIds().has(9)).toBe(false);
  });
});

describe('EntryStateActions deleting my own post (#1972)', () => {
  const deletePost = jest.fn<Observable<void>, [EntryDto]>();
  const openEntryId = signal<number | null>(null);
  let actions: EntryStateActions;
  let navigate: jest.SpyInstance;

  beforeEach(() => {
    deletePost.mockReset().mockReturnValue(of(undefined));
    openEntryId.set(null);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: ReaderApi, useValue: {} },
        EntryStateActions,
        { provide: EntryRowCache, useValue: {} },
        { provide: EntrySocialActs, useValue: {} },
        provideRouter([]),
        ...provideRouteListForTest({}),
        { provide: SubscriptionsStore, useValue: {} },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: LabelsStore, useValue: { removed$: EMPTY } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId, openEntry: signal(null), selection: () => ({ kind: 'all' }) },
        },
        { provide: ToastService, useValue: {} },
        { provide: ArticlePostActions, useValue: { deletePost } },
      ],
    });
    actions = TestBed.inject(EntryStateActions);
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
  });

  it('lets the row leave and recounts, its labels too, once the post is gone (#3228)', () => {
    actions.deletePost(anEntry({ id: 7, labels: [work] }));

    expect(TestBed.inject(ListContext).leavingIds().has(7)).toBe(true);
    expect(reloadCountsWithLabels).toHaveBeenCalledTimes(1);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('closes the article of the deleted post as Back does', () => {
    openEntryId.set(7);

    actions.deletePost(anEntry({ id: 7 }));

    expect(TestBed.inject(ListContext).leavingIds().has(7)).toBe(true);
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { entry: null, link: null } }),
    );
  });

  it('keeps the row when the post stays', () => {
    deletePost.mockReturnValue(EMPTY);

    actions.deletePost(anEntry({ id: 7 }));

    expect(TestBed.inject(ListContext).leavingIds().size).toBe(0);
    expect(reloadReadingCounts).not.toHaveBeenCalled();
  });
});

describe('EntryStateActions on a post deleted on its network (#1975)', () => {
  const show = jest.fn();
  const openEntryId = signal<number | null>(null);
  let navigate: jest.SpyInstance;

  beforeEach(() => {
    show.mockReset();
    openEntryId.set(null);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: ReaderApi, useValue: {} },
        EntryStateActions,
        { provide: EntryRowCache, useValue: {} },
        { provide: EntrySocialActs, useValue: {} },
        provideRouter([]),
        ...provideRouteListForTest({}),
        { provide: SubscriptionsStore, useValue: {} },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: LabelsStore, useValue: { reload: jest.fn(), removed$: EMPTY } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId, openEntry: signal(null), selection: () => ({ kind: 'all' }) },
        },
        { provide: ToastService, useValue: { show } },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    TestBed.inject(EntryStateActions);
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
  });

  it('says so, lets the row leave and closes its open article as Back does', () => {
    openEntryId.set(7);

    TestBed.inject(RemovedPosts).announce({ id: 7, network: 'bluesky' });

    expect(show).toHaveBeenCalledWith({ message: 'Deleted on Bluesky — removed here.' });
    expect(TestBed.inject(ListContext).leavingIds().has(7)).toBe(true);
    expect(reloadCountsWithLabels).toHaveBeenCalledTimes(1);
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { entry: null, link: null } }),
    );
  });

  it('leaves another open article alone', () => {
    openEntryId.set(8);

    TestBed.inject(RemovedPosts).announce({ id: 7, network: 'mastodon' });

    expect(show).toHaveBeenCalledWith({ message: 'Deleted on Mastodon — removed here.' });
    expect(TestBed.inject(ListContext).leavingIds().has(7)).toBe(true);
    expect(navigate).not.toHaveBeenCalled();
  });
});

describe('EntryStateActions voting (#2218)', () => {
  const setVote = jest.fn<Observable<void>, [EntryDto, VoteValue, ActOutcome]>(() => EMPTY);
  const refreshVote = jest.fn();
  const showProblem = jest.fn();
  const bumpCount = jest.fn();
  const openEntry = signal<EntryDto | null>(null);
  const selection = signal<Selection>({ kind: 'all', unread: false });
  let actions: EntryStateActions;

  const outcome = (call = 0): ActOutcome => setVote.mock.calls[call][2];
  const isLeaving = (id: number) => TestBed.inject(ListContext).leavingIds().has(id);

  beforeEach(() => {
    [setVote, refreshVote, showProblem, bumpCount].forEach((spy) => spy.mockClear());
    openEntry.set(null);
    selection.set({ kind: 'all', unread: false });
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: ReaderApi, useValue: {} },
        EntryStateActions,
        provideRouter([]),
        ...provideRouteListForTest({}, selection),
        { provide: EntryRowCache, useValue: {} },
        { provide: EntrySocialActs, useValue: { setVote, refreshVote } },
        { provide: SubscriptionsStore, useValue: { bumpCount } },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: LabelsStore, useValue: { removed$: EMPTY } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId: signal(null), openEntry },
        },
        { provide: ToastService, useValue: { showProblem } },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    actions = TestBed.inject(EntryStateActions);
  });

  it('votesThroughTheStoreAndToastsAFailure', () => {
    const entry = anEntry({ score: 3, myVote: 0 });

    actions.vote(entry, -1);
    const problem = { title: 'Nope', status: 500, type: 'about:blank' };
    outcome().onFailed(problem);

    expect(setVote).toHaveBeenCalledWith(entry, -1, expect.anything());
    expect(showProblem).toHaveBeenCalledWith(problem);
    expect(bumpCount).not.toHaveBeenCalled();
  });

  it('counts an up-vote into Liked and an un-vote out, once each goes out (#2587)', () => {
    actions.vote(anEntry({ id: 1, score: 3, myVote: 0 }), 1);
    actions.vote(anEntry({ id: 2, score: 3, myVote: 1 }), 0);
    expect(bumpCount).not.toHaveBeenCalled();

    outcome(0).onStarted?.();
    outcome(1).onStarted?.();

    expect(bumpCount.mock.calls).toEqual([
      ['liked', 1],
      ['liked', -1],
    ]);
  });

  it('counts nothing for a vote that neither reaches nor leaves an up-vote (#2587)', () => {
    actions.vote(anEntry({ id: 1, score: 3, myVote: 0 }), -1);
    actions.vote(anEntry({ id: 2, score: 3, myVote: -1 }), 0);

    outcome(0).onStarted?.();
    outcome(1).onStarted?.();

    expect(bumpCount).not.toHaveBeenCalled();
  });

  it('counts a vote that replaces a local like out of Liked unless it is an up-vote (#2587)', () => {
    actions.vote(anEntry({ id: 1, score: 3, myVote: 0, isLiked: true }), 1);
    actions.vote(anEntry({ id: 2, score: 3, myVote: 0, isLiked: true }), -1);
    actions.vote(anEntry({ id: 3, score: 3, myVote: 1, isLiked: true }), 0);

    outcome(0).onStarted?.();
    outcome(1).onStarted?.();
    outcome(2).onStarted?.();

    expect(bumpCount.mock.calls).toEqual([
      ['liked', -1],
      ['liked', -1],
    ]);
  });

  it('takes the count back and toasts when the up-vote fails (#2587)', () => {
    actions.vote(anEntry({ id: 1, score: 3, myVote: 0 }), 1);

    outcome().onStarted?.();
    outcome().onFailed({ title: 'Nope', status: 500, type: 'about:blank' });

    expect(bumpCount.mock.calls).toEqual([
      ['liked', 1],
      ['liked', -1],
    ]);
    expect(showProblem).toHaveBeenCalled();
  });

  it('leaves the Liked list on a down-vote there and comes back when that fails (#2587)', () => {
    selection.set({ kind: 'liked' });
    actions.vote(anEntry({ id: 9, score: 3, myVote: 1 }), -1);

    outcome().onStarted?.();
    expect(isLeaving(9)).toBe(true);

    outcome().onFailed({ title: 'Nope', status: 500, type: 'about:blank' });
    expect(isLeaving(9)).toBe(false);
  });

  it('refreshesTheVoteOnceWhenAVotableEntryOpens', () => {
    openEntry.set(anEntry({ id: 4, score: 3, myVote: 0 }));
    TestBed.tick();

    expect(refreshVote).toHaveBeenCalledTimes(1);
  });

  it('doesNotRefreshAgainWhenTheSameEntryChangesItsVote', () => {
    openEntry.set(anEntry({ id: 4, score: 3, myVote: 0 }));
    TestBed.tick();

    openEntry.set(anEntry({ id: 4, score: 4, myVote: 1 }));
    TestBed.tick();

    expect(refreshVote).toHaveBeenCalledTimes(1);
  });

  it('refreshesAgainForAnotherEntry', () => {
    openEntry.set(anEntry({ id: 4, score: 3, myVote: 0 }));
    TestBed.tick();

    openEntry.set(anEntry({ id: 5, score: 3, myVote: 0 }));
    TestBed.tick();

    expect(refreshVote).toHaveBeenCalledTimes(2);
  });

  it('leavesAnEntryWithoutAVoteAlone', () => {
    openEntry.set(anEntry({ id: 4, myVote: null }));
    TestBed.tick();

    expect(refreshVote).not.toHaveBeenCalled();
  });
});

describe("EntryStateActions with a story's list over the reader's (#2329)", () => {
  const routeSetState = jest.fn();
  const storySetState = jest.fn();
  const bumpCount = jest.fn();
  let story: TestListContext;
  let actions: EntryStateActions;

  beforeEach(() => {
    routeSetState.mockReset();
    storySetState.mockReset();
    actions = createActions({
      entries: { setState: routeSetState },
      subscriptions: { bumpCount },
      routeState: {
        openEntryId: signal(null),
        openEntry: signal(null),
        selection: signal<Selection>({ kind: 'kept' }),
      },
    });
    story = new TestListContext(
      { setState: storySetState } as unknown as EntriesStore,
      signal<Selection>({ kind: 'trending-story', id: 42, unread: false }),
    );
    TestBed.inject(ListCover).coverWith(
      { context: story, heading: {} as ListHeading, open: signal(true) },
      TestBed.inject(DestroyRef),
    );
  });

  it("changes the row in the story's list, which it does not leave, over Kept", () => {
    actions.keep(anEntry({ id: 9, isKept: true }));
    storySetState.mock.calls[0][2]?.onStarted?.();

    expect(storySetState).toHaveBeenCalledWith(9, { isKept: false }, expect.anything());
    expect(routeSetState).not.toHaveBeenCalled();
    expect(story.leavingIds().has(9)).toBe(false);
    expect(TestBed.inject(ListContext).leavingIds().has(9)).toBe(false);
  });
});

describe('EntryStateActions labelling a row (#2581)', () => {
  let saved = new Subject<unknown>();
  const shownRow = jest.fn((): EntryDto | null => null);
  const attachLabel = jest.fn(() => saved.asObservable());
  const detachLabel = jest.fn(() => saved.asObservable());
  const labels = {
    reload: jest.fn(),
    attach: jest.fn(() => of(undefined)),
    detach: jest.fn(() => of(undefined)),
    create: jest.fn(() => of(work)),
  };
  const showProblem = jest.fn();
  const selection = signal<Selection>({ kind: 'all', unread: false });
  let actions: EntryStateActions;

  const isLeaving = (id: number) => TestBed.inject(ListContext).leavingIds().has(id);
  const failTheSave = () =>
    saved.error(new HttpErrorResponse({ status: 500, error: { title: 'Broken' } }));

  beforeEach(() => {
    jest.clearAllMocks();
    shownRow.mockReset();
    saved = new Subject<unknown>();
    selection.set({ kind: 'all', unread: false });
    actions = createActions({
      entries: {},
      subscriptions: {},
      routeState: { openEntryId: signal(null), openEntry: signal(null), selection },
      rows: { entry: shownRow, attachLabel, detachLabel },
      labels,
      toast: { showProblem },
    });
  });

  it('attaches through the row cache', () => {
    const entry = anEntry({ id: 9, labels: [work] });

    actions.attachLabel(entry, home);

    expect(attachLabel).toHaveBeenCalledWith(9, home, expect.anything());
    expect(labels.attach).toHaveBeenCalledWith(9, 4);
  });

  it('attaches nothing that is already on the row', () => {
    actions.attachLabel(anEntry({ id: 9, labels: [work] }), work);

    expect(attachLabel).not.toHaveBeenCalled();
  });

  it('detaches nothing the row does not carry', () => {
    actions.detachLabel(anEntry({ id: 9, labels: [home] }), work);

    expect(detachLabel).not.toHaveBeenCalled();
  });

  it('reads the row as shown, not the copy the caller holds', () => {
    shownRow.mockReturnValue(anEntry({ id: 9, labels: [work] }));
    const heldSinceTheMenuOpened = anEntry({ id: 9 });

    actions.attachLabel(heldSinceTheMenuOpened, work);
    actions.detachLabel(heldSinceTheMenuOpened, work);

    expect(attachLabel).not.toHaveBeenCalled();
    expect(detachLabel).toHaveBeenCalledWith(9, work, expect.anything());
  });

  it('drops the detached label through the row cache', () => {
    const entry = anEntry({ id: 9, labels: [home, work] });

    actions.detachLabel(entry, work);

    expect(detachLabel).toHaveBeenCalledWith(9, work, expect.anything());
    expect(labels.detach).toHaveBeenCalledWith(9, 3);
  });

  it('reloads the label tallies once the change is saved', () => {
    actions.attachLabel(anEntry({ id: 9 }), work);
    expect(labels.reload).not.toHaveBeenCalled();

    saved.next(undefined);

    expect(labels.reload).toHaveBeenCalledTimes(1);
  });

  it('leaves the favorites list of the label it detaches', () => {
    selection.set({ kind: 'favorites', label: 3 });

    actions.detachLabel(anEntry({ id: 9, isFavorite: true, labels: [work] }), work);

    expect(isLeaving(9)).toBe(true);
  });

  it('stays in the favorites list of a label it keeps', () => {
    selection.set({ kind: 'favorites', label: 3 });

    actions.detachLabel(anEntry({ id: 9, isFavorite: true, labels: [home, work] }), home);

    expect(isLeaving(9)).toBe(false);
  });

  it('leaves the unlabeled list with any label it gains', () => {
    selection.set({ kind: 'kept', label: 'unlabeled' });

    actions.attachLabel(anEntry({ id: 9, isKept: true }), home);

    expect(isLeaving(9)).toBe(true);
  });

  it('stays in a list no label narrows', () => {
    selection.set({ kind: 'kept' });

    actions.detachLabel(anEntry({ id: 9, isKept: true, labels: [work] }), work);

    expect(isLeaving(9)).toBe(false);
  });

  it('stays among the labelled articles while it keeps another label (#3215)', () => {
    selection.set({ kind: 'labeled', unread: false });

    actions.detachLabel(anEntry({ id: 9, labels: [home, work] }), work);

    expect(isLeaving(9)).toBe(false);
  });

  it("leaves one label's articles with that label, whatever else it carries (#3215)", () => {
    selection.set({ kind: 'labeled', unread: false, label: 3 });

    actions.detachLabel(anEntry({ id: 9, labels: [home, work] }), work);

    expect(isLeaving(9)).toBe(true);
  });

  it('leaves the labelled articles with its last label and comes back when that fails (#3215)', () => {
    selection.set({ kind: 'labeled', unread: false });
    actions.detachLabel(anEntry({ id: 9, labels: [work] }), work);
    expect(isLeaving(9)).toBe(true);

    failTheSave();

    expect(isLeaving(9)).toBe(false);
  });

  it('comes back and says why when the change fails', () => {
    selection.set({ kind: 'favorites', label: 3 });
    actions.detachLabel(anEntry({ id: 9, isFavorite: true, labels: [work] }), work);

    failTheSave();

    expect(isLeaving(9)).toBe(false);
    expect(showProblem).toHaveBeenCalledWith(expect.objectContaining({ status: 500 }));
    expect(labels.reload).not.toHaveBeenCalled();
  });

  it('creates a label and attaches it', () => {
    const entry = anEntry({ id: 9 });
    const done = jest.fn();

    actions.createLabel(entry, 'Work').subscribe({ complete: done });

    expect(labels.create).toHaveBeenCalledWith('Work');
    expect(attachLabel).toHaveBeenCalledWith(9, work, expect.anything());
    expect(done).toHaveBeenCalled();
  });

  it('errors with the problem when the label cannot be created, attaching nothing', () => {
    labels.create.mockReturnValueOnce(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 409,
            error: { type: 'label_name_taken', title: 'Taken', status: 409 },
          }),
      ),
    );
    const failed = jest.fn();

    actions.createLabel(anEntry({ id: 9 }), 'Work').subscribe({ error: failed });

    expect(failed).toHaveBeenCalledWith(expect.objectContaining({ type: 'label_name_taken' }));
    expect(attachLabel).not.toHaveBeenCalled();
  });
});

describe('EntryStateActions toggling several labels on one row (#2581)', () => {
  const selection = signal<Selection>({ kind: 'all', unread: false });
  let requests: Subject<number[]>[];
  let cache: EntryRowCache;
  let actions: EntryStateActions;

  const isLeaving = (id: number) => TestBed.inject(ListContext).leavingIds().has(id);
  const send = () => {
    const request = new Subject<number[]>();
    requests.push(request);
    return request;
  };
  const succeed = (request: Subject<number[]>) => {
    request.next([]);
    request.complete();
  };
  const fail = (request: Subject<number[]>) =>
    request.error(new HttpErrorResponse({ status: 500, error: { title: 'Broken' } }));

  /** The row as the list on screen holds it, its own state loaded. */
  const showRow = (row: EntryDto): EntryDto => {
    cache.hold(cache.cached([row]), new Set([row.id]));
    cache.adoptStates([pickEntryState(row)], [row.id], cache.changesSince([row.id]));
    return row;
  };

  beforeEach(() => {
    requests = [];
    selection.set({ kind: 'all', unread: false });
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        EntryStateActions,
        EntryRowCache,
        { provide: ReaderApi, useValue: {} },
        { provide: SocialPostApi, useValue: {} },
        {
          provide: LabelsStore,
          useValue: {
            reload: jest.fn(),
            moveUnread: () => unreadMove,
            attach: send,
            detach: send,
            removed$: EMPTY,
          },
        },
        provideRouter([]),
        ...provideRouteListForTest({}, selection),
        { provide: SubscriptionsStore, useValue: {} },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId: signal(null), openEntry: signal(null) },
        },
        { provide: ToastService, useValue: { showProblem: jest.fn() } },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    cache = TestBed.inject(EntryRowCache);
    actions = TestBed.inject(EntryStateActions);
  });

  it('shows both labels ticked from one stale copy of the row', () => {
    const stale = anEntry({ id: 9 });
    const held = cache.cached([stale]);
    cache.hold(held, new Set([9]));

    actions.attachLabel(stale, work);
    actions.attachLabel(stale, home);

    expect(cache.entry(9)?.labels).toEqual([work, home]);
  });

  it('keeps a row among the labelled articles when its only label is swapped (#3215)', () => {
    selection.set({ kind: 'labeled', unread: false });
    const row = showRow(anEntry({ id: 9, labels: [work] }));

    actions.detachLabel(row, work);
    actions.attachLabel(row, home);

    expect(cache.entry(9)?.labels).toEqual([home]);
    expect(isLeaving(9)).toBe(false);
  });

  it.each<[string, Selection]>([
    ['the labelled articles', { kind: 'labeled', unread: false }],
    ["a label's folder under Kept", { kind: 'kept', label: 3 }],
  ])('brings a row back to %s when its label is ticked again (#3215)', (_case, shown) => {
    selection.set(shown);
    const row = showRow(anEntry({ id: 9, isKept: true, labels: [work] }));
    actions.detachLabel(row, work);
    expect(isLeaving(9)).toBe(true);

    actions.attachLabel(row, work);

    expect(isLeaving(9)).toBe(false);
  });

  it('shows a row with the label whose removal failed, though the other removal went through (#3215)', () => {
    selection.set({ kind: 'labeled', unread: false });
    const row = showRow(anEntry({ id: 9, labels: [work, home] }));
    actions.detachLabel(row, work);
    actions.detachLabel(row, home);
    expect(isLeaving(9)).toBe(true);

    fail(requests[0]);
    succeed(requests[1]);

    expect(cache.entry(9)?.labels).toEqual([work]);
    expect(isLeaving(9)).toBe(false);
  });

  it('keeps a row out of Unlabeled while one of two new labels goes through (#3215)', () => {
    selection.set({ kind: 'kept', label: 'unlabeled' });
    const row = showRow(anEntry({ id: 9, isKept: true }));
    actions.attachLabel(row, work);
    actions.attachLabel(row, home);

    fail(requests[0]);
    succeed(requests[1]);

    expect(cache.entry(9)?.labels).toEqual([home]);
    expect(isLeaving(9)).toBe(true);
  });

  it('takes a row out again when the label that brought it back is not saved (#3215)', () => {
    selection.set({ kind: 'labeled', unread: false });
    const row = showRow(anEntry({ id: 9, labels: [work] }));
    actions.detachLabel(row, work);
    succeed(requests[0]);
    actions.attachLabel(row, home);
    expect(isLeaving(9)).toBe(false);

    fail(requests[1]);

    expect(isLeaving(9)).toBe(true);
  });

  it("does not bring an un-kept row back to its label's folder under Kept (#3215)", () => {
    selection.set({ kind: 'kept', label: 3 });
    const row = showRow(anEntry({ id: 9, isKept: false, labels: [work] }));
    TestBed.inject(ListContext).markLeaving(9);

    actions.detachLabel(row, work);
    actions.attachLabel(row, work);

    expect(isLeaving(9)).toBe(true);
  });
});

describe('EntryStateActions taking a label off one of several copies (#3219)', () => {
  const selection = signal<Selection>({ kind: 'labeled', unread: false, label: 3 });
  const listed = signal<EntryDto[]>([]);
  const detach = jest.fn<Observable<number[]>, []>();
  let cache: EntryRowCache;
  let actions: EntryStateActions;

  const isLeaving = (id: number) => TestBed.inject(ListContext).leavingIds().has(id);
  const labelsOn = (id: number) => cache.entry(id)?.labels;

  /** One row of the list on screen, its copies folded into it, each with its own state loaded. */
  const showRow = (row: EntryDto): EntryDto => {
    const [held] = cache.cached([row]);
    cache.hold(held, new Set(held.ids));
    const states = [row, ...(row.duplicates ?? [])].map(pickEntryState);
    cache.adoptStates(states, held.ids, cache.changesSince(held.ids));
    listed.set([held.item()]);
    return held.item();
  };

  const showElsewhere = (row: EntryDto): void => {
    cache.hold(cache.cached([row]), new Set([row.id]));
    cache.adoptStates([pickEntryState(row)], [row.id], cache.changesSince([row.id]));
  };

  beforeEach(() => {
    jest.clearAllMocks();
    selection.set({ kind: 'labeled', unread: false, label: 3 });
    actions = createActions({
      entries: { entries: listed },
      subscriptions: {},
      routeState: { openEntryId: signal(null), openEntry: signal(null), selection },
      labels: { attach: jest.fn(() => of(undefined)), detach },
      toast: { showProblem: jest.fn() },
    });
    cache = TestBed.inject(EntryRowCache);
  });

  it('takes it off the copies the server took it off, and off no other', () => {
    const row = showRow(
      anEntry({
        id: 9,
        labels: [work],
        duplicates: [anEntry({ id: 10, labels: [work] }), anEntry({ id: 11, labels: [work] })],
      }),
    );
    detach.mockReturnValue(of([9, 10]));

    actions.detachLabel(row, work);

    expect(labelsOn(9)).toEqual([]);
    expect(labelsOn(10)).toEqual([]);
    expect(labelsOn(11)).toEqual([work]);
    expect(isLeaving(9)).toBe(true);
  });

  it("takes the row out of the label's folder when a copy under it loses the label for both", () => {
    const copy = anEntry({ id: 10, labels: [work] });
    showRow(anEntry({ id: 9, labels: [work], duplicates: [copy] }));
    detach.mockReturnValue(of([9, 10]));

    actions.detachLabel(copy, work);

    expect(labelsOn(9)).toEqual([]);
    expect(isLeaving(9)).toBe(true);
  });

  it('keeps the row whose own label was set by hand when a copy under it loses the label', () => {
    const copy = anEntry({ id: 10, labels: [work] });
    showRow(anEntry({ id: 9, labels: [work], duplicates: [copy] }));
    detach.mockReturnValue(of([10]));

    actions.detachLabel(copy, work);

    expect(labelsOn(9)).toEqual([work]);
    expect(isLeaving(9)).toBe(false);
  });

  it('takes it off a copy another list holds', () => {
    showRow(anEntry({ id: 9, labels: [work] }));
    showElsewhere(anEntry({ id: 10, labels: [home, work] }));
    detach.mockReturnValue(of([9, 10]));

    actions.detachLabel(listed()[0], work);

    expect(labelsOn(10)).toEqual([home]);
  });

  it('leaves the copies alone when a label is put on, which they never get', () => {
    const row = showRow(anEntry({ id: 9, duplicates: [anEntry({ id: 10, labels: [home] })] }));

    actions.attachLabel(row, work);

    expect(labelsOn(10)).toEqual([home]);
  });

  it('leaves the copies alone when the removal failed', () => {
    const row = showRow(
      anEntry({ id: 9, labels: [work], duplicates: [anEntry({ id: 10, labels: [work] })] }),
    );
    detach.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 500 })));

    actions.detachLabel(row, work);

    expect(labelsOn(9)).toEqual([work]);
    expect(labelsOn(10)).toEqual([work]);
    expect(isLeaving(9)).toBe(false);
  });

  it('keeps the label the reader puts back on the row before the removal is saved', () => {
    const row = showRow(anEntry({ id: 9, labels: [work] }));
    const removal = new Subject<number[]>();
    detach.mockReturnValue(removal);
    actions.detachLabel(row, work);
    actions.attachLabel(row, work);

    removal.next([9]);

    expect(labelsOn(9)).toEqual([work]);
    expect(isLeaving(9)).toBe(false);
  });
});

describe("EntryStateActions moving the labels' unread counts (#3228)", () => {
  const LABELS_URL = 'https://api.test/api/labels';
  const STATE_URL = 'https://api.test/api/entries/9/state';
  const row = signal<EntryDto>(anEntry());
  const subscriptions = {
    bumpCount: jest.fn(),
    markArticleRead: jest.fn(),
    markArticleUnread: jest.fn(),
  };
  const savedSearches = { markEntryRead: jest.fn(), markEntryUnread: jest.fn() };
  let cache: EntryRowCache;
  let store: EntriesStore;
  let labels: LabelsStore;
  let ctrl: HttpTestingController;
  let actions: EntryStateActions;

  const SERVER_ERROR = { status: 500, statusText: 'Server Error' };
  const refuse = (request: TestRequest) =>
    request.flush({ type: 'x', title: 't', status: 500 }, SERVER_ERROR);
  /** Work's, Home's and the total. */
  const unreadCounts = (): number[] => [
    ...labels.labels().map((label) => label.unreadCount),
    labels.unreadLabeledCount(),
  ];
  const answerTallies = (ofWork: number, ofHome: number, total: number): void => {
    const labels = [
      aLabelTally({ ...work, articleCount: 9, unreadCount: ofWork }),
      aLabelTally({ ...home, articleCount: 9, unreadCount: ofHome }),
    ];
    ctrl
      .expectOne(LABELS_URL)
      .flush(labelTallies({ labels, labeledCount: 14, unreadLabeledCount: total }));
  };
  const showRow = (entry: EntryDto): EntryDto => {
    const [held] = cache.cached([entry]);
    cache.hold(held, new Set(held.ids));
    const loaded = [entry, ...(entry.duplicates ?? []), ...(entry.foldedShares ?? [])].filter(
      (shown) => shown.stateLoaded,
    );
    const ids = loaded.map((shown) => shown.id);
    cache.adoptStates(loaded.map(pickEntryState), ids, cache.changesSince(ids));
    row.set(held.item());
    return held.item();
  };

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        EntryStateActions,
        provideRouter([]),
        ListCover,
        { provide: ListContext, useFactory: () => new TestListContext(inject(EntriesStore)) },
        { provide: SubscriptionsStore, useValue: subscriptions },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: savedSearches },
        { provide: FollowedStoriesStore, useValue: { recountUnread: jest.fn() } },
        { provide: TrendingUnreadStore, useValue: { recountUnread: jest.fn() } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId: signal(null), openEntry: signal(null) },
        },
        { provide: ToastService, useValue: { showProblem: jest.fn() } },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    TestBed.inject(TokenStore).set('account-a.jwt');
    cache = TestBed.inject(EntryRowCache);
    store = TestBed.inject(EntriesStore);
    labels = TestBed.inject(LabelsStore);
    ctrl = TestBed.inject(HttpTestingController);
    actions = TestBed.inject(EntryStateActions);
    labels.reload();
    answerTallies(5, 6, 10);
  });

  afterEach(() => {
    jest.restoreAllMocks();
    ctrl.verify();
    localStorage.clear();
  });

  const letTheTalliesGoStale = () =>
    jest.spyOn(Date, 'now').mockReturnValue(Date.now() + SIDEBAR_RELOAD_INTERVAL_MS);
  const stateRequest = (id: number) => ctrl.expectOne(`https://api.test/api/entries/${id}/state`);

  type Counts = [number, number, number];
  it.each<{ post: string; carried: LabelPill[]; atFirst: Counts; answered: Counts }>([
    {
      post: 'a copy of a post labelled elsewhere',
      carried: [],
      atFirst: [5, 6, 10],
      answered: [4, 6, 9],
    },
    {
      post: 'a labelled post its folder leaves out, muted or under an unread cross-post,',
      carried: [work],
      atFirst: [4, 6, 9],
      answered: [5, 6, 10],
    },
  ])('reading $post is corrected by the server', ({ carried, atFirst, answered }) => {
    letTheTalliesGoStale();

    actions.toggleRead(showRow(anEntry({ id: 9, labels: carried })));
    expect(unreadCounts()).toEqual(atFirst);
    ctrl.expectNone(LABELS_URL);
    ctrl.expectOne(STATE_URL).flush({ state: {} });

    answerTallies(...answered);
    expect(unreadCounts()).toEqual(answered);
  });

  describe('ten quick reads', () => {
    const ids = Array.from({ length: 10 }, (_, index) => index + 20);
    const read = (id: number) => actions.toggleRead(showRow(anEntry({ id, labels: [home] })));

    it('ask for the tallies once, after the last is saved', () => {
      letTheTalliesGoStale();
      ids.forEach(read);

      ids.forEach((id) => {
        ctrl.expectNone(LABELS_URL);
        stateRequest(id).flush({ state: {} });
      });

      answerTallies(5, 0, 0);
    });

    it('ask once when each is saved before the next, though they cross the answer', () => {
      letTheTalliesGoStale();

      ids.forEach((id) => {
        read(id);
        stateRequest(id).flush({ state: {} });
      });

      expect(ctrl.match(LABELS_URL)).toHaveLength(1);
      expect(unreadCounts()).toEqual([5, 0, 0]);
    });
  });

  it('two quick label changes ask for the tallies once, after the last is saved', () => {
    showRow(anEntry({ id: 9 }));
    actions.attachLabel(row(), work);
    actions.attachLabel(row(), home);

    ctrl.expectOne('https://api.test/api/entries/9/labels/3').flush(null);
    ctrl.expectNone(LABELS_URL);
    ctrl.expectOne('https://api.test/api/entries/9/labels/4').flush(null);

    answerTallies(6, 7, 11);
  });

  it('reading a post lowers each of its labels and the total once, asking for no tallies', () => {
    actions.toggleRead(showRow(anEntry({ id: 9, labels: [work, home] })));
    expect(unreadCounts()).toEqual([4, 5, 9]);

    ctrl.expectOne(STATE_URL).flush({ state: {} });
    actions.toggleRead(row());
    ctrl.expectOne(STATE_URL).flush({ state: {} });

    expect(unreadCounts()).toEqual([4, 5, 9]);
  });

  it('ticking a post read before lowers nothing', () => {
    actions.toggleRead(showRow(anEntry({ id: 9, isHidden: true, labels: [work] })));
    ctrl.expectOne(STATE_URL).flush({ state: {} });

    expect(unreadCounts()).toEqual([5, 6, 10]);
  });

  it('a refused read puts them back, and a retry lowers them again', () => {
    actions.toggleRead(showRow(anEntry({ id: 9, labels: [work] })));
    refuse(ctrl.expectOne(STATE_URL));
    expect(unreadCounts()).toEqual([5, 6, 10]);
    answerTallies(5, 6, 10);

    store.retry();
    expect(unreadCounts()).toEqual([4, 6, 9]);
    ctrl.expectOne(STATE_URL).flush({ state: {} });

    expect(unreadCounts()).toEqual([4, 6, 9]);
  });

  const netCalls = (lower: jest.Mock, raise: jest.Mock): number =>
    lower.mock.calls.length - raise.mock.calls.length;
  it.each<[string, () => number]>([
    [
      'subscription',
      () => netCalls(subscriptions.markArticleRead, subscriptions.markArticleUnread),
    ],
    ['saved-search', () => netCalls(savedSearches.markEntryRead, savedSearches.markEntryUnread)],
    ['story', () => 1 - TestBed.inject(StoryUnreadStore).countUnread(42)],
  ])('a refused read puts the %s count back, and a retry lowers it again', (_count, loweredBy) => {
    jest.clearAllMocks();
    TestBed.inject(StoryUnreadStore).adoptListed(42, [9]);
    actions.toggleRead(showRow(anEntry({ id: 9 })));
    expect(loweredBy()).toBe(1);
    refuse(ctrl.expectOne(STATE_URL));
    expect(loweredBy()).toBe(0);

    store.retry();
    expect(loweredBy()).toBe(1);
    ctrl.expectOne(STATE_URL).flush({ state: {} });

    expect(loweredBy()).toBe(1);
  });

  it.each<[string, Partial<EntryDto>]>([
    [
      'whose copy carries another label',
      { labels: [work], duplicates: [anEntry({ id: 10, labels: [home] })] },
    ],
    ['whose own labels have not loaded', { stateLoaded: false }],
  ])('reading a post %s lets the server settle them', (_case, over) => {
    actions.toggleRead(showRow(anEntry({ id: 9, ...over })));
    ctrl.expectNone(LABELS_URL);

    ctrl.expectOne(STATE_URL).flush({ state: {} });

    answerTallies(4, 5, 9);
    expect(unreadCounts()).toEqual([4, 5, 9]);
  });

  it('reading a post whose copy carries the same label asks for no tallies', () => {
    const copy = anEntry({ id: 10, labels: [work] });
    actions.toggleRead(showRow(anEntry({ id: 9, labels: [work], duplicates: [copy] })));

    ctrl.expectOne(STATE_URL).flush({ state: {} });

    expect(unreadCounts()).toEqual([4, 6, 9]);
  });

  describe('reading a row with a post folded under it', () => {
    const readRowOver = (folded: Partial<EntryDto>, row: Partial<EntryDto> = {}) => {
      const foldedShares = [anEntry({ id: 7, ...folded })];
      actions.toggleRead(showRow(anEntry({ id: 9, foldedShares, ...row })));
      ctrl.expectOne(STATE_URL).flush({ state: {} });
      ctrl.expectOne('https://api.test/api/entries/mark-read-batch').flush(null);
    };

    it.each<[string, Partial<EntryDto>]>([
      ['that carries a label', { labels: [work] }],
      ['whose labels have not loaded', { stateLoaded: false }],
    ])('%s lets the server settle them', (_case, folded) => {
      readRowOver(folded);

      answerTallies(4, 6, 9);
      expect(unreadCounts()).toEqual([4, 6, 9]);
    });

    it('that carries no label asks for no tallies', () => {
      readRowOver({ labels: [] });

      ctrl.expectNone(LABELS_URL);
    });

    it('that carries no label asks for tallies gone stale, under a row read before too', () => {
      letTheTalliesGoStale();

      readRowOver({ labels: [] }, { isHidden: true });

      answerTallies(4, 6, 9);
    });
  });

  it('labelling an unread post raises them at once, and a refusal lowers them', () => {
    actions.attachLabel(showRow(anEntry({ id: 9 })), work);
    expect(unreadCounts()).toEqual([6, 6, 11]);

    refuse(ctrl.expectOne('https://api.test/api/entries/9/labels/3'));

    expect(unreadCounts()).toEqual([5, 6, 10]);
    answerTallies(5, 6, 10);
  });

  it('taking the last label off an unread post lowers them at once', () => {
    actions.detachLabel(showRow(anEntry({ id: 9, labels: [work] })), work);
    expect(unreadCounts()).toEqual([4, 6, 9]);

    ctrl.expectOne('https://api.test/api/entries/9/labels/3').flush({ entryIds: [9] });

    answerTallies(4, 6, 9);
  });

  it('labelling a read post moves none of them', () => {
    actions.attachLabel(showRow(anEntry({ id: 9, isHidden: true })), work);

    expect(unreadCounts()).toEqual([5, 6, 10]);
    ctrl.expectOne('https://api.test/api/entries/9/labels/3').flush(null);
    answerTallies(5, 6, 10);
  });
});

describe('EntryStateActions when a label is deleted (#3215)', () => {
  const onlyWork = anEntry({ id: 1, isFavorite: true, labels: [work] });
  const both = anEntry({ id: 2, isFavorite: true, labels: [work, home] });
  const stateNotLoaded = anEntry({ id: 3, labels: [] });
  const removed = new Subject<number>();
  const selection = signal<Selection>({ kind: 'labeled', unread: false });
  let navigate: jest.SpyInstance;

  const leaving = () => [...TestBed.inject(ListContext).leavingIds()];

  beforeEach(() => {
    selection.set({ kind: 'labeled', unread: false });
    createActions({
      entries: { entries: signal([onlyWork, both, stateNotLoaded]) },
      subscriptions: {},
      routeState: { openEntryId: signal(1), openEntry: signal(null), selection },
      labels: { removed$: removed },
    });
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
  });

  it('takes the rows it alone labelled off the labelled articles, their open article staying', () => {
    removed.next(work.id);

    expect(leaving()).toEqual([1]);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('takes nothing off for a label the rows do not depend on', () => {
    removed.next(home.id);

    expect(leaving()).toEqual([]);
  });

  it.each<Selection>([
    { kind: 'favorites' },
    { kind: 'all', unread: false },
    { kind: 'labeled', unread: false, label: 3 },
  ])('leaves the rows of $kind $label alone', (other) => {
    selection.set(other);

    removed.next(work.id);

    expect(leaving()).toEqual([]);
  });

  it("takes them off beneath a story's list too", () => {
    const story = new TestListContext(
      { entries: signal([onlyWork]) } as unknown as EntriesStore,
      signal<Selection>({ kind: 'trending-story', id: 42, unread: false }),
    );
    TestBed.inject(ListCover).coverWith(
      { context: story, heading: {} as ListHeading, open: signal(true) },
      TestBed.inject(DestroyRef),
    );

    removed.next(work.id);

    expect(leaving()).toEqual([1]);
    expect(story.leavingIds().size).toBe(0);
  });
});

describe('EntryStateActions saving a flag the labels count (#2581)', () => {
  const setState = jest.fn();
  const reload = jest.fn();
  let actions: EntryStateActions;

  beforeEach(() => {
    jest.clearAllMocks();
    actions = createActions({
      entries: { setState },
      subscriptions: { bumpCount: jest.fn() },
      routeState: { openEntryId: signal(null), openEntry: signal(null) },
      labels: { reload },
    });
  });

  it('reloads the label tallies once an un-favorite is saved', () => {
    actions.favorite(anEntry({ id: 9, isFavorite: true }));
    expect(reload).not.toHaveBeenCalled();

    (setState.mock.calls[0][2] as StateSaveOutcome).onSaved?.();

    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('reloads the label tallies once a keep is saved', () => {
    actions.keep(anEntry({ id: 9 }));

    (setState.mock.calls[0][2] as StateSaveOutcome).onSaved?.();

    expect(reload).toHaveBeenCalledTimes(1);
  });
});

describe('EntryStateActions moving an entry into and out of each mark (#2587)', () => {
  interface MoveHooks {
    onStarted?: () => void;
    onFailed?: (problem: Problem) => void;
  }
  const moves: MoveHooks[] = [];
  const capture = (outcome: MoveHooks) => {
    moves.push(outcome);
    return EMPTY;
  };
  const bumpCount = jest.fn();
  const selection = signal<Selection>({ kind: 'all', unread: false });
  let actions: EntryStateActions;

  const isLeaving = (id: number) => TestBed.inject(ListContext).leavingIds().has(id);
  const lastMove = () => moves[moves.length - 1];

  const cases: {
    mark: Mark;
    action: string;
    joins: (actions: EntryStateActions) => void;
    leaves: (actions: EntryStateActions) => void;
  }[] = [
    {
      mark: 'favorites',
      action: 'favorite',
      joins: (on) => on.favorite(anEntry({ id: 9 })),
      leaves: (on) => on.favorite(anEntry({ id: 9, isFavorite: true })),
    },
    {
      mark: 'kept',
      action: 'keep',
      joins: (on) => on.keep(anEntry({ id: 9 })),
      leaves: (on) => on.keep(anEntry({ id: 9, isKept: true })),
    },
    {
      mark: 'shared',
      action: 'share and unshare',
      joins: (on) => on.share(anEntry({ id: 9 })),
      leaves: (on) => on.unshare(anEntry({ id: 9, isShared: true })),
    },
    {
      mark: 'liked',
      action: 'like',
      joins: (on) => on.like(anEntry({ id: 9 })),
      leaves: (on) => on.like(anEntry({ id: 9, isLiked: true })),
    },
    {
      mark: 'liked',
      action: 'vote',
      joins: (on) => on.vote(anEntry({ id: 9, score: 3, myVote: 0 }), 1),
      leaves: (on) => on.vote(anEntry({ id: 9, score: 3, myVote: 1 }), 0),
    },
    {
      mark: 'viewed',
      action: 'toggleRead',
      joins: (on) => on.toggleRead(anEntry({ id: 9, isHidden: true })),
      leaves: (on) => on.toggleRead(anEntry({ id: 9, isViewed: true, isHidden: true })),
    },
  ];

  beforeEach(() => {
    moves.length = 0;
    bumpCount.mockReset();
    selection.set({ kind: 'all', unread: false });
    actions = createActions({
      entries: {
        setState: (_id: number, _patch: EntryStatePatch, outcome: MoveHooks) => capture(outcome),
        setStateQuietly: (_id: number, _patch: EntryStatePatch, outcome: MoveHooks) =>
          capture(outcome),
      },
      socialActs: {
        setLiked: (_entry: EntryDto, _isLiked: boolean, outcome: MoveHooks) => capture(outcome),
        setVote: (_entry: EntryDto, _to: VoteValue, outcome: MoveHooks) => capture(outcome),
      },
      subscriptions: { bumpCount },
      routeState: { openEntryId: signal(null), openEntry: signal(null), selection },
      toast: { showProblem: jest.fn() },
    });
  });

  it.each(cases)('$action counts the entry into $mark once it goes out', ({ mark, joins }) => {
    joins(actions);
    expect(bumpCount).not.toHaveBeenCalled();

    lastMove().onStarted?.();

    expect(bumpCount.mock.calls).toEqual([[mark, 1]]);
  });

  it.each(cases)('$action takes $mark back when joining fails', ({ mark, joins }) => {
    joins(actions);

    lastMove().onStarted?.();
    lastMove().onFailed?.(aProblem);

    expect(bumpCount.mock.calls).toEqual([
      [mark, 1],
      [mark, -1],
    ]);
  });

  it.each(cases)('$action leaves the $mark view and comes back on failure', ({ mark, leaves }) => {
    selection.set({ kind: mark } as Selection);
    leaves(actions);

    lastMove().onStarted?.();
    expect(bumpCount.mock.calls).toEqual([[mark, -1]]);
    expect(isLeaving(9)).toBe(true);

    lastMove().onFailed?.(aProblem);
    expect(bumpCount.mock.calls).toEqual([
      [mark, -1],
      [mark, 1],
    ]);
    expect(isLeaving(9)).toBe(false);
  });

  it("runs the caller's own start along with the move's", () => {
    const onStarted = jest.fn();
    const mover = actions as unknown as {
      buildMarkMove: (
        entry: EntryDto,
        patch: EntryStatePatch,
        outcome: StateSaveOutcome,
      ) => MoveHooks;
    };

    mover.buildMarkMove(anEntry({ id: 9 }), { isFavorite: true }, { onStarted }).onStarted?.();

    expect(bumpCount).toHaveBeenCalledWith('favorites', 1);
    expect(onStarted).toHaveBeenCalledTimes(1);
  });

  it.each(cases)('$action stays in a view of another kind', ({ leaves }) => {
    leaves(actions);

    lastMove().onStarted?.();

    expect(isLeaving(9)).toBe(false);
  });
});

describe('EntryStateActions retrying a failed favorite from the banner (#2587)', () => {
  const bumpCount = jest.fn();
  let store: EntriesStore;
  let ctrl: HttpTestingController;
  let actions: EntryStateActions;

  const failWith500 = (request: TestRequest) =>
    request.flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
  const netFavorites = () =>
    bumpCount.mock.calls
      .filter(([mark]) => mark === 'favorites')
      .reduce((net, [, by]) => net + (by as number), 0);

  beforeEach(() => {
    bumpCount.mockReset();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        EntryStateActions,
        provideRouter([]),
        ListCover,
        { provide: ListContext, useFactory: () => new TestListContext(inject(EntriesStore)) },
        { provide: SubscriptionsStore, useValue: { bumpCount } },
        provideTrendingCountStub(badge),
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: TrendingUnreadStore, useValue: {} },
        { provide: LabelsStore, useValue: { reload: jest.fn(), removed$: EMPTY } },
        { provide: PageArticleSwap, useValue: { showPageOf } },
        {
          provide: ReaderRouteState,
          useValue: { openEntryId: signal(null), openEntry: signal(null) },
        },
        { provide: ToastService, useValue: {} },
        { provide: ArticlePostActions, useValue: {} },
      ],
    });
    TestBed.inject(TokenStore).set('account-a.jwt');
    store = TestBed.inject(EntriesStore);
    ctrl = TestBed.inject(HttpTestingController);
    actions = TestBed.inject(EntryStateActions);
    store.load({ view: 'all' });
    ctrl
      .expectOne((request) => request.url === 'https://api.test/api/entries')
      .flush({ entries: [anEntry({ id: 1 })], nextCursor: null });
  });

  afterEach(() => localStorage.clear());

  it('counts the favorite once net when the retry succeeds', () => {
    actions.favorite(store.entries()[0]);
    failWith500(ctrl.expectOne('https://api.test/api/entries/1/state'));
    expect(netFavorites()).toBe(0);

    store.retry();
    ctrl.expectOne('https://api.test/api/entries/1/state').flush({ state: {} });

    expect(netFavorites()).toBe(1);
    expect(store.entries()[0].isFavorite).toBe(true);
  });
});
