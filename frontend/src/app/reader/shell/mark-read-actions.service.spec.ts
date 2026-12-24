import { TestBed } from '@angular/core/testing';
import { DestroyRef, Signal, signal } from '@angular/core';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Observable, Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { PreferencesService } from '../../core/preferences/preferences.service';
import type { ConfirmOutcome } from '../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { ReaderApi } from '../reader-api';
import { SubscriptionDto } from '../models';
import { Selection } from '../query/query';
import { EntriesStore } from '../state/entries.store';
import { EntryRowCache } from '../state/entry-row-cache';
import { ListContext } from '../state/list-context';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { TrendingUnreadStore } from '../trending/trending-unread.store';
import { LabelsApi } from '../labels/labels.api';
import { LabelsStore } from '../labels/labels.store';
import { StoryUnreadStore } from '../state/story-unread.store';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { ReadingCounts } from '../state/reading-counts.service';
import { makeSubscription } from '../testing/subscription.factory';
import { MarkReadActions } from './mark-read-actions.service';
import { ListCover } from './list-cover';
import type { ListHeading } from './list-heading.service';
import { TestListContext, provideRouteListForTest } from '../../../testing/list-context-testing';
import { ToastService } from '../../shared/toast/toast.service';
import en from '../../../../public/i18n/en.json';

const subscription = (
  id: number,
  unreadCount: number,
  social: SubscriptionDto['social'],
): SubscriptionDto => makeSubscription({ id, unreadCount, social });

describe('MarkReadActions recounting after a mark-read', () => {
  const profileFeed = {
    ...subscription(1, 4, { network: 'bluesky', accountId: null, kind: 'profile' }),
    tags: [{ id: 5, name: 'News', color: null, icon: null, position: 0 }],
  };
  const homeFeed = subscription(2, 6, { network: 'bluesky', accountId: 3, kind: 'home' });
  const otherNetworkProfile = subscription(3, 8, {
    network: 'mastodon',
    accountId: null,
    kind: 'profile',
  });

  let actions: MarkReadActions;
  let subscriptions: SubscriptionsStore;
  let reloadReadingCounts: jest.SpyInstance;
  let dropTargetBadge: jest.SpyInstance;
  let fullLoad: jest.SpyInstance;
  const currentSelection = signal<Selection | null>(null);

  const unreadCounts = () => subscriptions.subscriptions().map((feed) => feed.unreadCount);

  const markSelectionRead = (selection: Selection) => {
    currentSelection.set(selection);
    actions.confirmMarkAllRead();
  };

  beforeEach(() => {
    localStorage.clear();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        MarkReadActions,
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        {
          provide: ConfirmService,
          useValue: { askOrStopAsking: () => of('confirmed' as const) },
        },
        ...provideRouteListForTest(
          {
            loadedAt: () => '2026-10-16T10:00:00Z',
            entries: () => [{ id: 3 }],
            load: jest.fn(),
            runThenReload: (mutation: Observable<void>, reload: () => void) =>
              mutation.subscribe({ next: reload, error: () => undefined }),
            withMutatingCue: <T>(mutation: T) => mutation,
          },
          currentSelection as Signal<Selection>,
        ),
        { provide: SavedSearchesStore, useValue: { load: jest.fn() } },
        { provide: FollowedStoriesStore, useValue: { recountUnread: jest.fn() } },
        { provide: LabelsStore, useValue: { reload: jest.fn(), markListRead: jest.fn() } },
        { provide: TrendingUnreadStore, useValue: { recountUnread: jest.fn() } },
        { provide: EntryRowCache, useValue: { markHiddenLocally: jest.fn() } },
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    const api = TestBed.inject(ReaderApi);
    for (const request of [
      'markRead',
      'markSearchRead',
      'markForYouRead',
      'markSavedSearchesRead',
      'markSingleSavedSearchRead',
      'markTrendingStoryRead',
      'markEntriesRead',
    ] as const) {
      jest.spyOn(api, request).mockReturnValue(of(undefined));
    }
    subscriptions = TestBed.inject(SubscriptionsStore);
    subscriptions.load();
    TestBed.inject(HttpTestingController)
      .expectOne('https://api.test/api/subscriptions')
      .flush({
        subscriptions: [profileFeed, homeFeed, otherNetworkProfile],
        favoritesCount: 0,
        keptCount: 0,
        viewedCount: 0,
        unreadTotals: {
          allItems: 0,
          tags: [{ id: 5, unreadCount: 4 }],
          networks: [],
          groups: { tags: 0, feeds: 0 },
        },
      });
    const readingCounts = TestBed.inject(ReadingCounts);
    reloadReadingCounts = jest.spyOn(readingCounts, 'reload').mockImplementation();
    dropTargetBadge = jest.spyOn(readingCounts, 'markTargetRead');
    fullLoad = jest.spyOn(subscriptions, 'load');
    actions = TestBed.inject(MarkReadActions);
  });

  it.each<Selection>([
    { kind: 'all', unread: true },
    { kind: 'tag', id: 5, unread: true },
    { kind: 'network', unread: true, network: 'bluesky' },
    { kind: 'network', unread: true, network: 'bluesky', feedKind: 'profile' },
    { kind: 'group', unread: true, group: 'tags' },
    { kind: 'search', unread: true, term: 'news' },
    { kind: 'for-you', unread: true },
    { kind: 'saved-searches', unread: true },
    { kind: 'saved-search', id: 7, unread: true },
  ])('leaves the badges to the server recount after marking $kind read', (selection) => {
    markSelectionRead(selection);

    expect(reloadReadingCounts).toHaveBeenCalledTimes(1);
    expect(fullLoad).not.toHaveBeenCalled();
    expect(unreadCounts()).toEqual([4, 6, 8]);
  });

  it("zeroes a feed's badge and recounts once after marking it read", () => {
    markSelectionRead({ kind: 'subscription', id: 1, unread: true });

    expect(reloadReadingCounts).toHaveBeenCalledTimes(1);
    expect(fullLoad).not.toHaveBeenCalled();
    expect(unreadCounts()).toEqual([0, 6, 8]);
  });

  it('drops the list badge before the mark-read answers', () => {
    jest.spyOn(TestBed.inject(ReaderApi), 'markRead').mockReturnValue(new Subject<void>());

    markSelectionRead({ kind: 'subscription', id: 1, unread: true });

    expect(unreadCounts()).toEqual([0, 6, 8]);
  });

  it('drops the badge of the marked list through the reading counts', () => {
    markSelectionRead({ kind: 'for-you', unread: true });

    expect(dropTargetBadge).toHaveBeenCalledWith({ scope: 'for-you' });
  });

  it('asks for the counts again when marking all read fails', () => {
    jest
      .spyOn(TestBed.inject(ReaderApi), 'markRead')
      .mockReturnValue(throwError(() => new Error('offline')));

    markSelectionRead({ kind: 'subscription', id: 1, unread: true });

    expect(reloadReadingCounts).toHaveBeenCalledTimes(1);
    expect(TestBed.inject(SavedSearchesStore).load).not.toHaveBeenCalled();
    expect(TestBed.inject(FollowedStoriesStore).recountUnread).not.toHaveBeenCalled();
  });

  describe('the labelled articles (#3228)', () => {
    let markArticlesRead: jest.SpyInstance;
    let labels: { reload: jest.Mock; markListRead: jest.Mock };

    beforeEach(() => {
      markArticlesRead = jest
        .spyOn(TestBed.inject(LabelsApi), 'markArticlesRead')
        .mockReturnValue(of(undefined));
      labels = TestBed.inject(LabelsStore) as unknown as typeof labels;
    });

    it.each<[string, Selection, number | undefined]>([
      ['all labels', { kind: 'labeled', unread: false }, undefined],
      ['one label', { kind: 'labeled', unread: true, label: 3 }, 3],
    ])('of %s are marked read up to when the list loaded', (_case, selection, label) => {
      markSelectionRead(selection);

      expect(actions.canMarkAllRead()).toBe(true);
      expect(markArticlesRead).toHaveBeenCalledWith(label, '2026-10-16T10:00:00Z');
      expect(labels.markListRead).toHaveBeenCalledWith(label);
      expect(labels.reload).toHaveBeenCalledTimes(1);
      expect(TestBed.inject(SavedSearchesStore).load).toHaveBeenCalledTimes(1);
    });

    it('get their counts back from the server when marking fails', () => {
      markArticlesRead.mockReturnValue(throwError(() => new Error('offline')));

      markSelectionRead({ kind: 'labeled', unread: false, label: 3 });

      expect(labels.reload).toHaveBeenCalledTimes(1);
    });

    it('are recounted after any other list, and after the entries above, are marked read', () => {
      markSelectionRead({ kind: 'all', unread: false });
      expect(labels.reload).toHaveBeenCalledTimes(1);

      actions.confirmMarkAboveRead([1, 2], jest.fn());

      expect(labels.reload).toHaveBeenCalledTimes(2);
    });

    it.each<Selection>([{ kind: 'favorites', label: 3 }, { kind: 'kept' }])(
      'keep Mark all read to themselves: $kind has none',
      (selection) => {
        currentSelection.set(selection);

        expect(actions.canMarkAllRead()).toBe(false);
      },
    );
  });

  it('marks a feed group read through the mark-read endpoint', () => {
    const markRead = jest.spyOn(TestBed.inject(ReaderApi), 'markRead');
    currentSelection.set({ kind: 'group', unread: true, group: 'tags' });

    actions.confirmMarkAllRead();

    expect(markRead).toHaveBeenCalledWith(
      { scope: 'group', group: 'tags' },
      '2026-10-16T10:00:00Z',
    );
  });

  it('recounts from the server after marking the entries above read', () => {
    currentSelection.set({ kind: 'all', unread: false });

    actions.confirmMarkAboveRead([1, 2], jest.fn());

    expect(reloadReadingCounts).toHaveBeenCalledTimes(1);
    expect(fullLoad).not.toHaveBeenCalled();
  });

  it('mark above read lowers the story counts at once', () => {
    const storyUnread = TestBed.inject(StoryUnreadStore);
    storyUnread.adoptListed(42, [1, 2, 3]);
    currentSelection.set({ kind: 'all', unread: false });

    actions.confirmMarkAboveRead([1, 2], jest.fn());

    expect(storyUnread.countUnread(42)).toBe(1);
  });

  it("shows the reader's rows read at once, then reloads its list", () => {
    const routeRows = TestBed.inject(ListContext).entries;
    currentSelection.set({ kind: 'tag', id: 5, unread: false });

    actions.confirmMarkAllRead();

    expect(routeRows.load).toHaveBeenCalledWith({ view: 'all', tag: 5 });
    expect(TestBed.inject(EntryRowCache).markHiddenLocally).toHaveBeenCalledWith([3]);
  });

  describe("a Trending story's list over the reader's (#2329)", () => {
    const story: Selection = { kind: 'trending-story', id: 42, unread: false };
    let storyRows: {
      loadedAt: () => string;
      entries: () => { id: number }[];
      load: jest.Mock;
      runThenReload: (
        mutation: { subscribe: (next: () => void) => void },
        reload: () => void,
      ) => void;
      withMutatingCue: <T>(mutation: T) => T;
    };
    const heading = {} as ListHeading;

    beforeEach(() => {
      storyRows = {
        loadedAt: () => '2026-10-16T11:00:00Z',
        entries: () => [{ id: 7 }, { id: 8 }],
        load: jest.fn(),
        runThenReload: (mutation, reload) => mutation.subscribe(reload),
        withMutatingCue: (mutation) => mutation,
      };
      const context = new TestListContext(storyRows as unknown as EntriesStore, signal(story));
      TestBed.inject(ListCover).coverWith(
        { context, heading, open: signal(true) },
        TestBed.inject(DestroyRef),
      );
      currentSelection.set({ kind: 'trending', window: 'day' });
    });

    it('marks the story read, shows its rows read at once and reloads only the story', () => {
      const markStoryRead = jest.spyOn(TestBed.inject(ReaderApi), 'markTrendingStoryRead');

      actions.confirmMarkAllRead();

      expect(markStoryRead).toHaveBeenCalledWith(42, '2026-10-16T11:00:00Z');
      expect(TestBed.inject(EntryRowCache).markHiddenLocally).toHaveBeenCalledWith([7, 8]);
      expect(storyRows.load).toHaveBeenCalledWith({ view: 'all', storyId: 42 });
      expect(TestBed.inject(ListContext).entries.load).not.toHaveBeenCalled();
      expect(reloadReadingCounts).toHaveBeenCalledTimes(1);
    });

    it("marks the story's rows above read, in every list that shows them", () => {
      actions.confirmMarkAboveRead([7], jest.fn());

      expect(TestBed.inject(EntryRowCache).markHiddenLocally).toHaveBeenCalledWith([7]);
    });

    it('offers mark all read for the story', () => {
      expect(actions.canMarkAllRead()).toBe(true);
    });
  });
});

describe('MarkReadActions confirmation (#2768)', () => {
  let actions: MarkReadActions;
  let preferences: PreferencesService;
  let askOrStopAsking: jest.Mock;
  let markRead: jest.SpyInstance;
  let markEntriesRead: jest.SpyInstance;
  let showToast: jest.Mock;

  const setUp = (outcome: ConfirmOutcome) => {
    showToast = jest.fn();
    askOrStopAsking = jest.fn(() => of(outcome));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        MarkReadActions,
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: ConfirmService, useValue: { askOrStopAsking } },
        { provide: ToastService, useValue: { show: showToast } },
        ...provideRouteListForTest(
          {
            loadedAt: () => '2026-10-16T10:00:00Z',
            entries: () => [{ id: 3 }],
            load: jest.fn(),
            runThenReload: (mutation: Observable<void>, reload: () => void) =>
              mutation.subscribe({ next: reload, error: () => undefined }),
            withMutatingCue: <T>(mutation: T) => mutation,
          },
          signal<Selection>({ kind: 'all', unread: true }) as Signal<Selection>,
        ),
        { provide: SavedSearchesStore, useValue: { load: jest.fn() } },
        { provide: FollowedStoriesStore, useValue: { recountUnread: jest.fn() } },
        { provide: LabelsStore, useValue: { reload: jest.fn(), markListRead: jest.fn() } },
        { provide: TrendingUnreadStore, useValue: { recountUnread: jest.fn() } },
        { provide: EntryRowCache, useValue: { markHiddenLocally: jest.fn() } },
      ],
    });
    const api = TestBed.inject(ReaderApi);
    markRead = jest.spyOn(api, 'markRead').mockReturnValue(of(undefined));
    markEntriesRead = jest.spyOn(api, 'markEntriesRead').mockReturnValue(of(undefined));
    jest.spyOn(TestBed.inject(ReadingCounts), 'reload').mockImplementation();
    preferences = TestBed.inject(PreferencesService);
    actions = TestBed.inject(MarkReadActions);
  };

  it('marks all read after a plain confirmation and keeps asking', () => {
    setUp('confirmed');

    actions.confirmMarkAllRead();

    expect(markRead).toHaveBeenCalledTimes(1);
    expect(preferences.confirmMarkRead()).toBe(true);
    expect(showToast).not.toHaveBeenCalled();
    expect(TestBed.inject(SavedSearchesStore).load).toHaveBeenCalledTimes(1);
    expect(TestBed.inject(FollowedStoriesStore).recountUnread).toHaveBeenCalledTimes(1);
    expect(TestBed.inject(TrendingUnreadStore).recountUnread).toHaveBeenCalledTimes(1);
  });

  it('turns the confirmation off when the user confirms for good', () => {
    setUp('confirmedChecked');

    actions.confirmMarkAllRead();

    expect(markRead).toHaveBeenCalledTimes(1);
    expect(preferences.confirmMarkRead()).toBe(false);
    expect(showToast).toHaveBeenCalledWith({ message: en.reader.markReadConfirmationOff });
  });

  it('marks above read and turns the confirmation off when confirmed for good', () => {
    setUp('confirmedChecked');

    actions.confirmMarkAboveRead([1, 2], jest.fn());

    expect(markEntriesRead).toHaveBeenCalledWith([1, 2]);
    expect(TestBed.inject(SavedSearchesStore).load).toHaveBeenCalledTimes(1);
    expect(TestBed.inject(FollowedStoriesStore).recountUnread).toHaveBeenCalledTimes(1);
    expect(TestBed.inject(TrendingUnreadStore).recountUnread).toHaveBeenCalledTimes(1);
    expect(preferences.confirmMarkRead()).toBe(false);
  });

  it('marks nothing and keeps asking when the user cancels', () => {
    setUp('cancelled');

    actions.confirmMarkAllRead();
    actions.confirmMarkAboveRead([1, 2], jest.fn());

    expect(markRead).not.toHaveBeenCalled();
    expect(markEntriesRead).not.toHaveBeenCalled();
    expect(preferences.confirmMarkRead()).toBe(true);
  });

  it('marks all read without asking when the account turned the confirmation off', () => {
    setUp('cancelled');
    preferences.setConfirmMarkRead(false);

    actions.confirmMarkAllRead();

    expect(askOrStopAsking).not.toHaveBeenCalled();
    expect(markRead).toHaveBeenCalledTimes(1);
  });

  it('marks above read without asking when the account turned the confirmation off', () => {
    setUp('cancelled');
    preferences.setConfirmMarkRead(false);

    actions.confirmMarkAboveRead([1, 2], jest.fn());

    expect(askOrStopAsking).not.toHaveBeenCalled();
    expect(markEntriesRead).toHaveBeenCalledWith([1, 2]);
  });
});
