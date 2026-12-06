import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { effect } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { of } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { ReaderApi } from '../reader-api';
import { SIDEBAR_RELOAD_INTERVAL_MS } from './sidebar-freshness';
import { socialFeedGroup } from './social-sections';
import { SubscriptionsStore } from './subscriptions.store';
import { SubscriptionRows } from './subscription-rows';
import {
  buildTagTree,
  flattenTagTree,
  rootsOf,
  siblingIdsByTagId,
  siblingIdsOf,
  tagLabel,
  tagNodesById,
  tagsInTreeOrder,
  untaggedSubscriptions,
} from './subscription-derivations';
import {
  NotificationCountDto,
  SubscriptionDto,
  SubscriptionTagDto,
  TagDto,
  UnreadTotalsDto,
} from '../models';
import { YourStreamTallyDto, NO_YOUR_STREAM_TALLY } from '../sidebar-totals';
import { TrendingUnopened } from '../trending/trending.models';
import { TrendingWindowService } from '../trending/trending-window.service';
import { anEntry } from '../../../testing/entry-testing';
import { makeSubscription } from '../testing/subscription.factory';
import { makeTag } from '../testing/tag.factory';
import { INCLUDED_EVERYWHERE } from '../tag-inclusion';

const tag = (id: number, name: string): TagDto => ({
  id,
  name,
  color: null,
  icon: null,
  position: 0,
  parentId: null,
  ...INCLUDED_EVERYWHERE,
});
const sub = (id: number, unread: number, tags = [] as SubscriptionTagDto[]): SubscriptionDto => ({
  id,
  feedId: id * 10,
  title: `s${id}`,
  faviconUrl: null,
  customTitle: null,
  feedUrl: `https://f/${id}`,
  siteUrl: null,
  description: null,
  imageUrl: null,
  status: 'active',
  sourceFormat: 'xml',
  createdAt: 'x',
  lastFetchedAt: null,
  lastSuccessfulFetchAt: null,
  lastNewContentAt: null,
  nextFetchAt: null,
  consecutiveFailures: 0,
  lastErrorMessage: null,
  position: 0,
  tags,
  unreadCount: unread,
  entryCount: 0,
  includeInAllItems: true,
  includeInForYou: true,
  includeInYourStream: true,
  includeInSavedSearches: true,
  includeInTrending: true,
  language: null,
  languageEditable: true,
  social: null,
});

interface CountTotals {
  favorites?: number;
  kept?: number;
  shared?: number;
  liked?: number;
  viewed?: number;
  trending?: TrendingUnopened;
  yourStream?: YourStreamTallyDto;
  unreadTotals?: Partial<UnreadTotalsDto>;
  notifications?: NotificationCountDto[];
}

const unreadTotalsDto = (over: Partial<UnreadTotalsDto> = {}): UnreadTotalsDto => ({
  allItems: 0,
  forYou: 0,
  tags: [],
  networks: [],
  groups: { tags: 0, feeds: 0 },
  ...over,
});

const counts = <Row>(subscriptions: Row[], totals: CountTotals = {}) => ({
  subscriptions,
  favoritesCount: totals.favorites ?? 0,
  keptCount: totals.kept ?? 0,
  sharedCount: totals.shared ?? 0,
  likedCount: totals.liked ?? 0,
  viewedCount: totals.viewed ?? 0,
  trending: totals.trending ?? { window: 'day', unopened: 0 },
  yourStream: totals.yourStream ?? { available: false, unreadCount: 0, entryCount: 0 },
  unreadTotals: unreadTotalsDto(totals.unreadTotals),
  notifications: totals.notifications ?? [],
});

describe('subscription derivations', () => {
  const subscriptions = [
    sub(1, 3, [tag(10, 'News'), tag(20, 'Tech')]),
    sub(2, 6, [tag(20, 'Tech')]),
    sub(3, 0, []),
  ];
  it("takes a tag's unread from the tag totals, not the sum of its feeds", () => {
    const tree = buildTagTree(
      subscriptions,
      [],
      new Map([
        [10, 2],
        [20, 5],
      ]),
    );
    expect(tree.map((node) => [node.tag.name, node.unreadCount])).toEqual([
      ['News', 2],
      ['Tech', 5],
    ]);
    expect(
      tree
        .find((node) => node.tag.name === 'Tech')!
        .subscriptions.map((subscription) => subscription.id),
    ).toEqual([1, 2]);
  });
  it('lists untagged subs', () => {
    expect(untaggedSubscriptions(subscriptions).map((subscription) => subscription.id)).toEqual([
      3,
    ]);
  });

  it('orders untagged feeds by their position', () => {
    const at = (id: number, position: number): SubscriptionDto => ({ ...sub(id, 0), position });
    expect(
      untaggedSubscriptions([at(1, 2), at(2, 0), at(3, 1)]).map((subscription) => subscription.id),
    ).toEqual([2, 3, 1]);
  });

  it("sums a tag's entry counts from its feeds, like its unread count", () => {
    const tree = buildTagTree([
      { ...sub(1, 0, [tag(7, 'News')]), entryCount: 30 },
      { ...sub(2, 0, [tag(7, 'News')]), entryCount: 12 },
    ]);
    expect(tree[0].entryCount).toBe(42);
  });
});

describe('buildTagTree with an explicit tag order', () => {
  const orderedTags: TagDto[] = [
    {
      id: 20,
      name: 'Tech',
      color: null,
      icon: null,
      position: 0,
      parentId: null,
      ...INCLUDED_EVERYWHERE,
    },
    {
      id: 10,
      name: 'News',
      color: null,
      icon: null,
      position: 1,
      parentId: null,
      ...INCLUDED_EVERYWHERE,
    },
    {
      id: 30,
      name: 'Empty',
      color: null,
      icon: null,
      position: 2,
      parentId: null,
      ...INCLUDED_EVERYWHERE,
    },
  ];
  // A sub carrying one tag, with an explicit per-tag (feed) position.
  const inTag = (id: number, tagId: number, feedPos: number): SubscriptionDto =>
    sub(id, 1, [
      {
        id: tagId,
        name: 'x',
        color: null,
        icon: null,
        position: feedPos,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
    ]);

  it('orders nodes by tag.position, includes empty tags, and orders feeds per-tag', () => {
    const subscriptions = [inTag(1, 20, 1), inTag(2, 20, 0), inTag(3, 10, 0)];
    const tree = buildTagTree(subscriptions, orderedTags);
    // Nodes follow the tag order, and the empty tag still appears.
    expect(tree.map((node) => node.tag.name)).toEqual(['Tech', 'News', 'Empty']);
    // Feeds within Tech follow their per-tag position: sub 2 (0) before sub 1 (1).
    expect(tree[0].subscriptions.map((subscription) => subscription.id)).toEqual([2, 1]);
    expect(tree[2].subscriptions).toEqual([]);
  });

  const reading = { ...tag(1, 'Reading'), position: 0 };
  const longReads = { ...tag(2, 'Long reads'), position: 1, parentId: 1 };
  const essays = { ...tag(3, 'Essays'), position: 2, parentId: 1 };
  const tech = { ...tag(4, 'Tech'), position: 3 };

  it('builds grandchildren under their parent and counts a top tag across its whole subtree', () => {
    const grandReading = makeTag(1, 'Reading');
    const grandLongReads = makeTag(2, 'Long reads', { parentId: 1 });
    const grandEssays = makeTag(3, 'Essays', { parentId: 2 });
    const essayFeed = makeSubscription({
      id: 30,
      entryCount: 4,
      tags: [{ ...grandEssays, position: 0 }],
    });

    const [root] = buildTagTree([essayFeed], [grandReading, grandLongReads, grandEssays]);

    expect(root.children.map((child) => child.tag.id)).toEqual([2]);
    expect(root.children[0].children.map((grandchild) => grandchild.tag.id)).toEqual([3]);
    expect(root.entryCount).toBe(4);
    expect(flattenTagTree([root]).map((node) => node.tag.id)).toEqual([1, 2, 3]);
  });

  it('counts every tag below a node, at any depth', () => {
    const [root] = buildTagTree(
      [],
      [
        makeTag(1, 'Reading'),
        makeTag(2, 'Long reads', { parentId: 1 }),
        makeTag(3, 'Essays', { parentId: 2 }),
        makeTag(4, 'Poems', { parentId: 1 }),
      ],
    );

    expect(flattenTagTree([root]).map((node) => [node.tag.id, node.descendantCount])).toEqual([
      [1, 3],
      [2, 1],
      [3, 0],
      [4, 0],
    ]);
  });

  it('orders and groups siblings at every level', () => {
    const nested = [
      makeTag(1, 'Reading'),
      makeTag(2, 'Long reads', { parentId: 1 }),
      makeTag(3, 'Essays', { parentId: 2 }),
      makeTag(4, 'Poems', { parentId: 2 }),
    ];

    expect(tagsInTreeOrder(nested).map((entry) => entry.id)).toEqual([1, 2, 3, 4]);
    expect(siblingIdsByTagId(nested).get(3)).toEqual([3, 4]);
  });

  it('labels a grandchild with its whole path', () => {
    const nested = [
      makeTag(1, 'Reading'),
      makeTag(2, 'Long reads', { parentId: 1 }),
      makeTag(3, 'Essays', { parentId: 2 }),
    ];

    expect(tagLabel(nested[2], nested)).toBe('Reading / Long reads / Essays');
  });

  it('nests children under their parent in position order and lists only roots at the top', () => {
    const tree = buildTagTree([], [reading, longReads, essays, tech]);
    expect(tree.map((node) => node.tag.name)).toEqual(['Reading', 'Tech']);
    expect(tree[0].children.map((node) => node.tag.name)).toEqual(['Long reads', 'Essays']);
    expect(tree[1].children).toEqual([]);
  });

  it('keeps a child under its parent before the tag list has loaded', () => {
    const subscriptions = [
      sub(1, 0, [{ ...reading, position: 0 }]),
      sub(2, 0, [{ ...longReads, position: 0 }]),
    ];
    const tree = buildTagTree(subscriptions);
    expect(tree.map((node) => node.tag.name)).toEqual(['Reading']);
    expect(tree[0].children.map((node) => node.tag.parentId)).toEqual([1]);
  });

  it('shows a child whose parent is not in the list as a root', () => {
    const tree = buildTagTree([], [{ ...tag(9, 'Orphan'), parentId: 99 }]);
    expect(tree.map((node) => node.tag.name)).toEqual(['Orphan']);
  });

  it("counts a feed carrying both the parent and its child once in the parent's entry total", () => {
    const both = {
      ...sub(1, 0, [
        { ...reading, position: 0 },
        { ...longReads, position: 0 },
      ]),
      entryCount: 5,
    };
    const childOnly = { ...sub(2, 0, [{ ...longReads, position: 1 }]), entryCount: 3 };
    const tree = buildTagTree([both, childOnly], [reading, longReads]);
    expect(tree[0].entryCount).toBe(8);
    expect(tree[0].children[0].entryCount).toBe(8);
  });

  it("reads a parent's unread from the totals instead of summing its children", () => {
    const tree = buildTagTree(
      [],
      [reading, longReads],
      new Map([
        [1, 7],
        [2, 4],
      ]),
    );
    expect(tree[0].unreadCount).toBe(7);
    expect(tree[0].children[0].unreadCount).toBe(4);
  });

  it('flattens roots and children in display order', () => {
    const tree = buildTagTree([], [reading, longReads, tech]);
    expect(flattenTagTree(tree).map((node) => node.tag.name)).toEqual([
      'Reading',
      'Long reads',
      'Tech',
    ]);
  });

  it('orders tags as the tree shows them: each root followed by its children', () => {
    expect(
      tagsInTreeOrder([reading, tech, essays, longReads]).map((listed) => listed.name),
    ).toEqual(['Reading', 'Essays', 'Long reads', 'Tech']);
  });

  it('counts a tag whose parent is unknown among the roots', () => {
    const orphan = { ...tag(5, 'Orphan'), parentId: 99 };
    expect(rootsOf([reading, longReads, orphan, tech]).map((root) => root.name)).toEqual([
      'Reading',
      'Orphan',
      'Tech',
    ]);
  });

  it("orders a root among the roots and a child among its parent's children", () => {
    const tags = [reading, longReads, essays, tech];
    expect(siblingIdsOf(tags, tech)).toEqual([1, 4]);
    expect(siblingIdsOf(tags, essays)).toEqual([2, 3]);
  });

  it('finds no siblings for a tag missing from the list', () => {
    expect(siblingIdsOf([reading, tech], longReads)).toEqual([]);
  });

  it('hands out a sibling list the caller may reorder without touching the next one', () => {
    const tags = [reading, tech];
    siblingIdsOf(tags, reading).reverse();
    expect(siblingIdsOf(tags, reading)).toEqual([1, 4]);
  });

  it('looks up a child node by its id', () => {
    const byId = tagNodesById(buildTagTree([], [reading, longReads, tech]));
    expect(byId.get(2)?.tag.name).toBe('Long reads');
  });
});

describe('SubscriptionsStore', () => {
  let store: SubscriptionsStore;
  let ctrl: HttpTestingController;
  let tokens: TokenStore;
  beforeEach(() => {
    localStorage.clear();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    tokens = TestBed.inject(TokenStore);
    tokens.set('user-a.jwt');
    store = TestBed.inject(SubscriptionsStore);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it('loads and exposes derived signals', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3, [tag(20, 'Tech')]), sub(2, 6, [tag(20, 'Tech')])],
      favoritesCount: 4,
      unreadTotals: unreadTotalsDto({ allItems: 4, tags: [{ id: 20, unreadCount: 4 }] }),
      notifications: [],
      keptCount: 2,
      sharedCount: 3,
      trending: { window: 'day', unopened: 2 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });
    expect(store.trendingUnopened()).toEqual({ window: 'day', unopened: 2 });
    expect(store.totalUnread()).toBe(4);
    expect(store.tagTree()[0].unreadCount).toBe(4);
    expect(store.favoritesCount()).toBe(4);
    expect(store.keptCount()).toBe(2);
    expect(store.sharedCount()).toBe(3);
    expect(store.loading()).toBe(false);
  });

  it('takes Your stream tally from a counts reload', () => {
    const tally = { available: true, unreadCount: 3, entryCount: 8 };
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(counts([sub(1, 3)]));
    expect(store.yourStream().available).toBe(false);

    store.reloadCountsQuietly();
    ctrl
      .expectOne('https://api.test/api/subscriptions/counts')
      .flush({ ...counts([{ id: 1, unreadCount: 3, entryCount: 3 }]), yourStream: tally });

    expect(store.yourStream()).toEqual(tally);
  });

  it('treats a full load without a Your stream tally as unavailable', () => {
    store.load();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(
        counts([sub(1, 3)], { yourStream: { available: true, unreadCount: 3, entryCount: 8 } }),
      );

    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      ...counts([sub(1, 3)], { favorites: 4 }),
      yourStream: undefined,
    });

    expect(store.yourStream()).toEqual(NO_YOUR_STREAM_TALLY);
    expect(store.favoritesCount()).toBe(4);
  });

  it('treats a counts answer without a Your stream tally as unavailable and still applies the rest', () => {
    store.load();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(
        counts([sub(1, 3)], { yourStream: { available: true, unreadCount: 3, entryCount: 8 } }),
      );

    store.reloadCountsQuietly();
    ctrl.expectOne('https://api.test/api/subscriptions/counts').flush({
      ...counts([{ id: 1, unreadCount: 3, entryCount: 3 }], { favorites: 9 }),
      yourStream: undefined,
    });

    expect(store.yourStream()).toEqual(NO_YOUR_STREAM_TALLY);
    expect(store.favoritesCount()).toBe(9);
  });

  it('keeps the same Your stream tally across a counts poll that changed nothing', () => {
    store.load();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(
        counts([sub(1, 3)], { yourStream: { available: true, unreadCount: 3, entryCount: 8 } }),
      );
    const held = store.yourStream();

    store.reloadCountsQuietly();
    ctrl.expectOne('https://api.test/api/subscriptions/counts').flush({
      ...counts([{ id: 1, unreadCount: 3, entryCount: 3 }]),
      yourStream: { available: true, unreadCount: 3, entryCount: 8 },
    });

    expect(store.yourStream()).toBe(held);
  });

  it('holds the notification counts the full load carries', () => {
    store.load();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(counts([sub(1, 3)], { notifications: [{ network: 'bluesky', unseenCount: 4 }] }));

    expect(store.notificationCounts().get('bluesky')).toBe(4);
    expect(store.unseenNotificationsTotal()).toBe(4);
  });

  it('cancels an older subscription request when a newer load starts', () => {
    store.load();
    const olderRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    store.load();
    const newerRequest = ctrl.expectOne('https://api.test/api/subscriptions');

    newerRequest.flush({
      subscriptions: [sub(1, 5)],
      favoritesCount: 0,
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      unreadTotals: unreadTotalsDto({ allItems: 5 }),
      notifications: [],
    });

    expect(olderRequest.cancelled).toBe(true);
    expect(store.totalUnread()).toBe(5);
  });

  it('cancels every older request before an identity change can expose it', () => {
    store.load();
    store.load();
    const [olderRequest, newerRequest] = ctrl.match('https://api.test/api/subscriptions');

    newerRequest.flush({
      subscriptions: [sub(1, 5)],
      favoritesCount: 0,
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      unreadTotals: unreadTotalsDto(),
      notifications: [],
    });
    tokens.clear();
    TestBed.tick();

    expect(olderRequest.cancelled).toBe(true);
  });

  it('makes a previous empty result unresolved while the current account reloads', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [],
      favoritesCount: 0,
      unreadTotals: unreadTotalsDto(),
      notifications: [],
      keptCount: 0,
      sharedCount: 0,
      viewedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });
    expect(store.resolved()).toBe(true);

    store.load();

    expect(store.resolved()).toBe(false);
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3)],
      favoritesCount: 0,
      unreadTotals: unreadTotalsDto(),
      notifications: [],
      keptCount: 0,
      sharedCount: 0,
      viewedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });
    expect(store.resolved()).toBe(true);
  });

  describe('when the signed-in identity changes', () => {
    it('drops the completed subscription state from the previous user', () => {
      store.load();
      ctrl.expectOne('https://api.test/api/subscriptions').flush({
        subscriptions: [sub(1, 3)],
        favoritesCount: 2,
        unreadTotals: unreadTotalsDto(),
        notifications: [],
        keptCount: 1,
        sharedCount: 2,
        viewedCount: 4,
        trending: { window: 'day', unopened: 2 },
        yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      });

      tokens.clear();
      TestBed.tick();

      expect(store.subscriptions()).toEqual([]);
      expect(store.favoritesCount()).toBe(0);
      expect(store.keptCount()).toBe(0);
      expect(store.sharedCount()).toBe(0);
      expect(store.viewedCount()).toBe(0);
      expect(store.trendingUnopened()).toEqual({ window: 'day', unopened: 0 });
      expect(store.resolved()).toBe(false);
    });

    it('forgets the notification counts', () => {
      store.load();
      ctrl
        .expectOne('https://api.test/api/subscriptions')
        .flush(counts([sub(1, 3)], { notifications: [{ network: 'bluesky', unseenCount: 4 }] }));

      tokens.clear();
      TestBed.tick();

      expect(store.unseenNotificationsTotal()).toBe(0);
    });

    it('abandons a subscription request from the previous user', () => {
      store.load();
      const stale = ctrl.expectOne('https://api.test/api/subscriptions');

      tokens.clear();
      TestBed.tick();

      expect(stale.cancelled).toBe(true);
      expect(store.loading()).toBe(false);
      expect(store.resolved()).toBe(false);
    });

    it('loads the next user even when the previous result is still fresh', () => {
      jest.useFakeTimers({ now: new Date('2026-08-27T16:00:00Z') });
      store.loadIfStale();
      ctrl.expectOne('https://api.test/api/subscriptions').flush({
        subscriptions: [],
        favoritesCount: 0,
        unreadTotals: unreadTotalsDto(),
        notifications: [],
        keptCount: 0,
        sharedCount: 0,
        viewedCount: 0,
        trending: { window: 'day', unopened: 0 },
        yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      });

      tokens.clear();
      tokens.set('user-b.jwt');
      TestBed.tick();
      store.loadIfStale();

      ctrl.expectOne('https://api.test/api/subscriptions').flush({
        subscriptions: [sub(2, 1)],
        favoritesCount: 0,
        unreadTotals: unreadTotalsDto(),
        notifications: [],
        keptCount: 0,
        sharedCount: 0,
        viewedCount: 0,
        trending: { window: 'day', unopened: 0 },
        yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      });
      expect(store.subscriptions().map((subscription) => subscription.id)).toEqual([2]);
      jest.useRealTimers();
    });
  });

  it('loads sidebar counts at most once per freshness window', () => {
    jest.useFakeTimers({ now: new Date('2026-08-27T16:00:00Z') });

    store.loadIfStale();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 2)],
      favoritesCount: 0,
      unreadTotals: unreadTotalsDto(),
      notifications: [],
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });
    store.loadIfStale();
    ctrl.expectNone('https://api.test/api/subscriptions');

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS - 1);
    store.loadIfStale();
    ctrl.expectNone('https://api.test/api/subscriptions');

    jest.advanceTimersByTime(1);
    store.loadIfStale();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3)],
      favoritesCount: 0,
      unreadTotals: unreadTotalsDto(),
      notifications: [],
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });

    jest.useRealTimers();
  });

  it('optimistically bumps favourite/kept totals, clamped at zero', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3)],
      favoritesCount: 1,
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      unreadTotals: unreadTotalsDto(),
      notifications: [],
    });
    store.bumpCount('favorites', 1);
    expect(store.favoritesCount()).toBe(2);
    store.bumpCount('favorites', -5);
    expect(store.favoritesCount()).toBe(0); // never negative
    store.bumpCount('kept', 1);
    expect(store.keptCount()).toBe(1);
  });

  it('bumps the shared total, clamped at zero', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3)],
      favoritesCount: 0,
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
      unreadTotals: unreadTotalsDto(),
      notifications: [],
    });
    store.bumpCount('shared', -1);
    expect(store.sharedCount()).toBe(0);
    store.bumpCount('shared', 1);
    expect(store.sharedCount()).toBe(1);
  });

  it('loads the liked total and bumps it, clamped at zero', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(counts([sub(1, 3)], { liked: 2 }));
    expect(store.likedCount()).toBe(2);

    store.bumpCount('liked', 1);
    expect(store.likedCount()).toBe(3);
    store.bumpCount('liked', -5);
    expect(store.likedCount()).toBe(0);
  });

  it('forgets the liked total when the signed-in identity changes', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(counts([sub(1, 3)], { liked: 2 }));

    tokens.clear();
    TestBed.tick();

    expect(store.likedCount()).toBe(0);
  });

  it('optimistically decrements unread', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3, [tag(20, 'Tech')]), sub(2, 6)],
      favoritesCount: 0,
      unreadTotals: unreadTotalsDto(),
      notifications: [],
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });
    store.markArticleRead(anEntry({ subscriptionId: 1 }));
    expect(store.subscriptions().find((subscription) => subscription.id === 1)!.unreadCount).toBe(
      2,
    );
  });

  describe('reading an article with copies (#1679)', () => {
    const bluesky = (id: number, unread: number): SubscriptionDto => ({
      ...sub(id, unread),
      social: { network: 'bluesky', accountId: 1, kind: 'home' },
    });
    const unreadOf = (id: number) =>
      store.subscriptions().find((subscription) => subscription.id === id)!.unreadCount;

    beforeEach(() => {
      store.load();
      ctrl.expectOne('https://api.test/api/subscriptions').flush(
        counts([bluesky(1, 3), bluesky(2, 5)], {
          unreadTotals: {
            allItems: 8,
            tags: [{ id: 3, unreadCount: 4 }],
            networks: [{ network: 'bluesky', unreadCount: 8, profilesUnreadCount: 0 }],
          },
        }),
      );
    });

    const withCopy = (copyOverrides = {}) =>
      anEntry({
        subscriptionId: 1,
        duplicates: [anEntry({ id: 2, subscriptionId: 2, ...copyOverrides })],
      });

    it('moves every copy and restores it, leaving the scope totals to the server', () => {
      const entry = withCopy();

      store.markArticleRead(entry);

      expect([unreadOf(1), unreadOf(2)]).toEqual([2, 4]);
      expect(store.totalUnread()).toBe(8);
      expect(store.unreadTotals().networks.get('bluesky')).toBe(8);

      store.markArticleUnread(entry);

      expect([unreadOf(1), unreadOf(2)]).toEqual([3, 5]);
    });

    it('leaves a hidden copy alone', () => {
      store.markArticleRead(withCopy({ isHidden: true }));

      expect([unreadOf(1), unreadOf(2)]).toEqual([2, 5]);
    });
  });

  it('optimistically patches the exclusion flags in place', () => {
    store.load();
    ctrl.expectOne('https://api.test/api/subscriptions').flush({
      subscriptions: [sub(1, 3), sub(2, 6)],
      favoritesCount: 0,
      unreadTotals: unreadTotalsDto(),
      notifications: [],
      keptCount: 0,
      sharedCount: 0,
      trending: { window: 'day', unopened: 0 },
      yourStream: { available: false, unreadCount: 0, entryCount: 0 },
    });
    store.patchLocal(1, { includeInAllItems: false });
    expect(
      store.subscriptions().find((subscription) => subscription.id === 1)!.includeInAllItems,
    ).toBe(false);
    expect(
      store.subscriptions().find((subscription) => subscription.id === 1)!.includeInForYou,
    ).toBe(true);
    expect(
      store.subscriptions().find((subscription) => subscription.id === 2)!.includeInAllItems,
    ).toBe(true);
    store.patchLocal(1, { includeInForYou: false });
    expect(
      store.subscriptions().find((subscription) => subscription.id === 1)!.includeInForYou,
    ).toBe(false);
  });

  it('exposes unhealthy feeds and their count', () => {
    store.storedSubscriptions.set([
      {
        ...sub(1, 0),
        title: 'Bravo',
        status: 'erroring',
        lastSuccessfulFetchAt: '2020-01-01T00:00:00Z',
      },
      { ...sub(2, 0), title: 'Alpha', status: 'gone' },
      { ...sub(3, 0), status: 'active' },
    ]);
    expect(store.unhealthy().map((subscription) => subscription.id)).toEqual([2, 1]);
    expect(store.unhealthyCount()).toBe(2);
  });

  it('captures a problem on error', () => {
    store.load();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });
    expect(store.error()?.status).toBe(500);
    expect(store.loading()).toBe(false);
  });

  describe('with social feeds', () => {
    const taggedList: SubscriptionDto = {
      ...sub(5, 2, [tag(20, 'Tech')]),
      entryCount: 40,
      includeInAllItems: false,
      social: { network: 'bluesky', accountId: 3, kind: 'list' },
    };
    const untaggedHome: SubscriptionDto = {
      ...sub(6, 4),
      entryCount: 80,
      includeInAllItems: false,
      social: { network: 'bluesky', accountId: 3, kind: 'home' },
    };
    const untaggedProfile: SubscriptionDto = {
      ...sub(7, 8),
      entryCount: 160,
      social: { network: 'mastodon', accountId: null, kind: 'profile' },
    };

    beforeEach(() => {
      store.load();
      ctrl.expectOne('https://api.test/api/subscriptions').flush({
        ...counts(
          [
            { ...sub(1, 1, [tag(20, 'Tech')]), entryCount: 10 },
            { ...sub(2, 16, []), entryCount: 20 },
            taggedList,
            untaggedHome,
            untaggedProfile,
          ],
          {
            unreadTotals: {
              allItems: 25,
              tags: [{ id: 20, unreadCount: 3 }],
              groups: { tags: 3, feeds: 16 },
              networks: [
                { network: 'bluesky', unreadCount: 6, profilesUnreadCount: 0 },
                { network: 'mastodon', unreadCount: 8, profilesUnreadCount: 8 },
              ],
            },
          },
        ),
        socialAccounts: [
          { id: 3, network: 'bluesky', handle: '@alice.bsky.social', status: 'connected' },
        ],
      });
    });

    it('lists a tagged private feed under its tag and counts its unread there', () => {
      const tech = store.tagTree().find((node) => node.tag.name === 'Tech');

      expect(tech?.subscriptions.map((subscription) => subscription.id)).toEqual([1, 5]);
      expect(tech?.unreadCount).toBe(3);
    });

    it('never lists a social feed in the untagged feeds', () => {
      expect(store.untagged().map((subscription) => subscription.id)).toEqual([2]);
    });

    it("counts each sidebar section's own unread, once", () => {
      expect(store.feedGroupCounts().tags.unreadCount).toBe(3);
      expect(store.feedGroupCounts().feeds.unreadCount).toBe(16);
    });

    it("sums each sidebar section's own posts, social feeds only where tagged", () => {
      expect(store.feedGroupCounts().tags.entryCount).toBe(10 + 40);
      expect(store.feedGroupCounts().feeds.entryCount).toBe(20);
    });

    it('keeps a private feed out of the All items total but counts a profile feed', () => {
      expect(store.totalUnread()).toBe(1 + 16 + 8);
    });

    it('groups social feeds by network, private ones per account and profile feeds as the Feeds group, each Home titled', () => {
      expect(store.socialSections()).toEqual([
        {
          network: 'bluesky',
          networkAccounts: [
            { id: 3, network: 'bluesky', handle: '@alice.bsky.social', status: 'connected' },
          ],
          accounts: [
            {
              accountId: 3,
              handle: '@alice.bsky.social',
              subscriptions: [{ ...untaggedHome, title: 'Home@bsky' }, taggedList],
            },
          ],
          groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
          unreadCount: 6,
          entryCount: 120,
          saved: null,
          showsHandles: false,
          notificationsUnseen: 0,
        },
        {
          network: 'mastodon',
          networkAccounts: [],
          accounts: [],
          groups: {
            search: socialFeedGroup([], 0),
            profile: socialFeedGroup([untaggedProfile], 8),
          },
          unreadCount: 8,
          entryCount: 160,
          saved: null,
          showsHandles: false,
          notificationsUnseen: 0,
        },
      ]);
    });

    it("reads each feed's network from the loaded list and forgets it on logout", () => {
      const rows = TestBed.inject(SubscriptionRows);
      const networkOf = (id: number) => rows.find(id)?.social?.network ?? null;
      expect([networkOf(6), networkOf(7), networkOf(1)]).toEqual(['bluesky', 'mastodon', null]);

      tokens.clear();
      TestBed.tick();

      expect(networkOf(6)).toBeNull();
    });
  });
});

describe('SubscriptionsStore quiet reload', () => {
  let store: SubscriptionsStore;
  let ctrl: HttpTestingController;

  /** A settled store, one poll interval old, so a quiet reload may fire. */
  const settleAndAge = (
    subscriptions: SubscriptionDto[],
    unreadTotals: CountTotals['unreadTotals'] = {},
  ) => {
    store.load();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(counts(subscriptions, { favorites: 1, kept: 2, viewed: 3, unreadTotals }));
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
  };

  beforeEach(() => {
    localStorage.clear();
    jest.useFakeTimers({ now: new Date('2026-08-29T16:00:00Z') });
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    store = TestBed.inject(SubscriptionsStore);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('refreshes every count without ever raising the loading flag', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadQuietlyIfStale();
    expect(store.loading()).toBe(false);

    ctrl.expectOne('https://api.test/api/subscriptions').flush(
      counts([sub(1, 7)], {
        favorites: 4,
        kept: 5,
        shared: 4,
        viewed: 6,
        unreadTotals: { allItems: 7 },
      }),
    );
    expect(store.totalUnread()).toBe(7);
    expect(store.favoritesCount()).toBe(4);
    expect(store.keptCount()).toBe(5);
    expect(store.sharedCount()).toBe(4);
    expect(store.viewedCount()).toBe(6);
    expect(store.loading()).toBe(false);
  });

  it('stands aside until a real load has resolved the store', () => {
    // Boot order: the shell injects the poll before its own first load runs. A
    // tick that fetched here would stamp the freshness clock, silence that
    // load for a whole window, and leave `resolved` false — so the onboarding
    // redirect would never get to decide anything.
    store.reloadQuietlyIfStale();
    ctrl.expectNone('https://api.test/api/subscriptions');
    expect(store.resolved()).toBe(false);

    store.loadIfStale();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(counts([sub(1, 2)]));
    expect(store.resolved()).toBe(true);
  });

  it('waits out a tick already on the wire instead of stacking on it', () => {
    settleAndAge([sub(1, 1)]);
    store.reloadQuietlyIfStale();
    const slowTick = ctrl.expectOne('https://api.test/api/subscriptions');
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);

    store.reloadQuietlyIfStale();

    ctrl.expectNone('https://api.test/api/subscriptions');
    expect(slowTick.cancelled).toBe(false);
    slowTick.flush(counts([sub(1, 4)], { unreadTotals: { allItems: 4 } }));
    expect(store.totalUnread()).toBe(4);
  });

  it('leaves a load in flight alone, so its resolved state still lands', () => {
    settleAndAge([sub(1, 1)]);
    store.load();
    const pendingLoad = ctrl.expectOne('https://api.test/api/subscriptions');
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);

    store.reloadQuietlyIfStale();
    ctrl.expectNone('https://api.test/api/subscriptions');
    expect(pendingLoad.cancelled).toBe(false);

    pendingLoad.flush(counts([sub(1, 4)], { unreadTotals: { allItems: 4 } }));
    expect(store.totalUnread()).toBe(4);
    expect(store.resolved()).toBe(true);
  });

  it('takes over a tick on the wire when a deliberate reload follows', () => {
    settleAndAge([sub(1, 5)], { allItems: 5 });
    store.reloadQuietlyIfStale();
    const staleTick = ctrl.expectOne('https://api.test/api/subscriptions');

    store.reloadQuietly();

    expect(staleTick.cancelled).toBe(true);
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(counts([sub(1, 0)], { unreadTotals: { allItems: 2 } }));
    expect(store.totalUnread()).toBe(2);
  });

  it('leaves a load in flight alone when a deliberate reload follows', () => {
    settleAndAge([sub(1, 1)]);
    store.load();
    const pendingLoad = ctrl.expectOne('https://api.test/api/subscriptions');

    store.reloadQuietly();

    ctrl.expectNone('https://api.test/api/subscriptions');
    expect(pendingLoad.cancelled).toBe(false);
    pendingLoad.flush(counts([sub(1, 4)], { unreadTotals: { allItems: 4 } }));
    expect(store.resolved()).toBe(true);
  });

  it('drops a response the user has overtaken by reading an entry', () => {
    settleAndAge([sub(1, 5)]);
    store.reloadQuietlyIfStale();
    const tick = ctrl.expectOne('https://api.test/api/subscriptions');

    // The user reads one entry while the tick is on the wire. The response was
    // counted before that, so adopting it would put the badge back up to 5.
    store.markArticleRead(anEntry({ subscriptionId: 1 }));
    tick.flush(counts([sub(1, 5)], { favorites: 9, kept: 9, viewed: 9 }));

    expect(store.subscriptions()[0].unreadCount).toBe(4);
    expect(store.favoritesCount()).toBe(1);
  });

  it('adopts the server counts again on the tick after a local change', () => {
    settleAndAge([sub(1, 5)]);
    store.reloadQuietlyIfStale();
    const overtaken = ctrl.expectOne('https://api.test/api/subscriptions');
    store.markArticleRead(anEntry({ subscriptionId: 1 }));
    overtaken.flush(counts([sub(1, 5)]));

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadQuietlyIfStale();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush(counts([sub(1, 2)], { favorites: 7, kept: 8, viewed: 9 }));

    expect(store.subscriptions()[0].unreadCount).toBe(2);
    expect(store.favoritesCount()).toBe(7);
  });

  it('never takes resolved back, so a tick cannot re-fire the onboarding redirect', () => {
    settleAndAge([]);
    const resolvedSeen: boolean[] = [];
    TestBed.runInInjectionContext(() => effect(() => resolvedSeen.push(store.resolved())));
    TestBed.tick();

    store.reloadQuietlyIfStale();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(counts([]));
    TestBed.tick();

    expect(resolvedSeen).toEqual([true]);
  });

  it('swallows a failed tick instead of raising the error banner', () => {
    settleAndAge([sub(1, 5)], { allItems: 5 });

    store.reloadQuietlyIfStale();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush({ type: 'x', title: 't', status: 500 }, { status: 500, statusText: 'err' });

    expect(store.error()).toBeNull();
    expect(store.totalUnread()).toBe(5);
  });

  it('abandons a tick from the previous user on logout', () => {
    settleAndAge([sub(1, 5)]);
    store.reloadQuietlyIfStale();
    const tick = ctrl.expectOne('https://api.test/api/subscriptions');

    TestBed.inject(TokenStore).clear();
    TestBed.tick();

    // Cancelled outright, so the previous user's counts can never land in the
    // next user's sidebar — the response is off the wire, not merely ignored.
    expect(tick.cancelled).toBe(true);
    expect(store.subscriptions()).toEqual([]);
    expect(store.favoritesCount()).toBe(0);
  });
});

describe('SubscriptionsStore against an API that answers synchronously', () => {
  // An interceptor or a cache can answer without ever leaving the process. The
  // subscription is then already closed by the time it reaches the in-flight
  // slot, and parking it there would stop the poll for the rest of the session.
  const respond = (unread: number) => ({
    subscriptions: [sub(1, unread)],
    favoritesCount: 0,
    unreadTotals: unreadTotalsDto({ allItems: unread }),
    notifications: [],
    keptCount: 0,
    sharedCount: 0,
    viewedCount: 0,
    trending: { window: 'day', unopened: 0 },
    yourStream: { available: false, unreadCount: 0, entryCount: 0 },
  });

  it('keeps ticking after a response that never left the process', () => {
    jest.useFakeTimers({ now: new Date('2026-08-29T16:00:00Z') });
    let unread = 1;
    const subscriptions = jest.fn(() => of(respond(++unread)));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        SubscriptionsStore,
        { provide: ReaderApi, useValue: { subscriptions } },
        provideAccountIdentity(),
      ],
    });
    const store = TestBed.inject(SubscriptionsStore);

    store.load();
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadQuietlyIfStale();
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadQuietlyIfStale();

    expect(subscriptions).toHaveBeenCalledTimes(3);
    expect(store.totalUnread()).toBe(4);
    jest.useRealTimers();
  });
});

describe('SubscriptionsStore counts-only reload', () => {
  let store: SubscriptionsStore;
  let ctrl: HttpTestingController;

  const list = 'https://api.test/api/subscriptions';
  const countsUrl = 'https://api.test/api/subscriptions/counts';

  const countsBody = (
    subscriptions: { id: number; unreadCount: number; entryCount?: number }[],
    totals: CountTotals = {},
  ) =>
    counts(
      subscriptions.map((subscription) => ({ entryCount: 0, ...subscription })),
      totals,
    );

  /** A settled store, one interval old, so a counts tick may fire. */
  const settleAndAge = (subscriptions: SubscriptionDto[]) => {
    store.load();
    ctrl.expectOne(list).flush(counts(subscriptions, { favorites: 1, kept: 2, viewed: 3 }));
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
  };

  beforeEach(() => {
    localStorage.clear();
    jest.useFakeTimers({ now: new Date('2026-08-29T16:00:00Z') });
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        provideAccountIdentity(),
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    store = TestBed.inject(SubscriptionsStore);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('reloads counts on demand, before the freshness window has passed', () => {
    store.load();
    ctrl.expectOne(list).flush(counts([sub(1, 2)], { unreadTotals: { allItems: 2 } }));

    store.reloadCountsQuietly();

    ctrl.expectNone(list);
    ctrl
      .expectOne(countsUrl)
      .flush(countsBody([{ id: 1, unreadCount: 0 }], { unreadTotals: { allItems: 0 } }));
    expect(store.totalUnread()).toBe(0);
  });

  it('adopts the totals of an overtaken recount and asks again for the feed counts', () => {
    store.load();
    ctrl.expectOne(list).flush(counts([sub(1, 2)], { unreadTotals: { allItems: 2 } }));

    store.reloadCountsQuietly();
    store.bumpCount('favorites', 1);
    ctrl
      .expectOne(countsUrl)
      .flush(countsBody([{ id: 1, unreadCount: 0 }], { unreadTotals: { allItems: 0 } }));

    expect(store.totalUnread()).toBe(0);
    expect(store.subscriptions()[0].unreadCount).toBe(2);

    ctrl
      .expectOne(countsUrl)
      .flush(
        countsBody([{ id: 1, unreadCount: 0 }], { favorites: 1, unreadTotals: { allItems: 0 } }),
      );

    expect(store.subscriptions()[0].unreadCount).toBe(0);
    expect(store.favoritesCount()).toBe(1);
  });

  it("lets a poll's All items land when an article is read while it is out", () => {
    settleAndAge([sub(1, 5)]);
    store.reloadCountsIfStale();
    const tick = ctrl.expectOne(countsUrl);

    store.markArticleRead(anEntry({ subscriptionId: 1 }));
    tick.flush(countsBody([{ id: 1, unreadCount: 7 }], { unreadTotals: { allItems: 7 } }));

    expect(store.totalUnread()).toBe(7);
    expect(store.subscriptions()[0].unreadCount).toBe(4);
  });

  it('takes notification counts from a counts tick even when overtaken by a local edit', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadCountsIfStale();
    store.bumpCount('favorites', 1);
    ctrl.expectOne(countsUrl).flush(
      countsBody([{ id: 1, unreadCount: 2 }], {
        notifications: [{ network: 'mastodon', unseenCount: 2 }],
      }),
    );

    expect(store.unseenNotifications()).toEqual([{ network: 'mastodon', unseenCount: 2 }]);
  });

  it('adopts the Trending count of a counts tick (#2017)', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadCountsIfStale();
    ctrl
      .expectOne(countsUrl)
      .flush(countsBody([{ id: 1, unreadCount: 2 }], { trending: { window: 'day', unopened: 3 } }));

    expect(store.trendingUnopened()).toEqual({ window: 'day', unopened: 3 });
  });

  it('asks every tick for the window the sidebar links to, and asks again when it changes (D40)', () => {
    settleAndAge([sub(1, 2)]);
    const windows = TestBed.inject(TrendingWindowService);

    windows.set('week');
    TestBed.tick();
    const refetch = ctrl.expectOne((request) => request.url === countsUrl);
    expect(refetch.request.params.get('trendingWindow')).toBe('week');
    refetch.flush(
      countsBody([{ id: 1, unreadCount: 2 }], { trending: { window: 'week', unopened: 5 } }),
    );
    expect(store.trendingUnopened()).toEqual({ window: 'week', unopened: 5 });
  });

  it('adopts the Trending counts even from a tick a local edit overtook (#2017)', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadCountsIfStale();
    const tick = ctrl.expectOne(countsUrl);
    store.bumpCount('favorites', 1);
    tick.flush(
      countsBody([{ id: 1, unreadCount: 2 }], { trending: { window: 'day', unopened: 3 } }),
    );

    expect(store.trendingUnopened()).toEqual({ window: 'day', unopened: 3 });
  });

  it('fetches the cheap counts endpoint, not the full list', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadCountsIfStale();

    ctrl.expectNone(list);
    ctrl.expectOne(countsUrl).flush(
      countsBody([{ id: 1, unreadCount: 7 }], {
        favorites: 4,
        kept: 5,
        liked: 2,
        viewed: 6,
        unreadTotals: { allItems: 7 },
      }),
    );
    expect(store.totalUnread()).toBe(7);
    expect(store.favoritesCount()).toBe(4);
    expect(store.keptCount()).toBe(5);
    expect(store.likedCount()).toBe(2);
    expect(store.viewedCount()).toBe(6);
    expect(store.loading()).toBe(false);
  });

  it('adopts the scope totals of a counts tick', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadCountsIfStale();
    ctrl.expectOne(countsUrl).flush(
      countsBody([{ id: 1, unreadCount: 2 }], {
        unreadTotals: { allItems: 1, tags: [{ id: 20, unreadCount: 1 }] },
      }),
    );

    expect(store.unreadTotals().allItems).toBe(1);
    expect(store.unreadTotals().tags.get(20)).toBe(1);
  });

  it('adopts the For You unread count of a counts tick', () => {
    settleAndAge([sub(1, 2)]);

    store.reloadCountsIfStale();
    ctrl.expectOne(countsUrl).flush(
      countsBody([{ id: 1, unreadCount: 2 }], {
        unreadTotals: { allItems: 1, forYou: 4, tags: [{ id: 20, unreadCount: 1 }] },
      }),
    );

    expect(store.forYouUnread()).toBe(4);
  });

  it('keeps the same totals object when a tick changes none of them', () => {
    settleAndAge([sub(1, 2)]);
    const before = store.unreadTotals();

    store.reloadCountsIfStale();
    ctrl.expectOne(countsUrl).flush(countsBody([{ id: 1, unreadCount: 2 }]));

    expect(store.unreadTotals()).toBe(before);
  });

  it('moves a tag node when the tick changes its tag total', () => {
    settleAndAge([sub(1, 2, [tag(20, 'Tech')])]);
    expect(store.tagTree()[0].unreadCount).toBe(0);

    store.reloadCountsIfStale();
    ctrl.expectOne(countsUrl).flush(
      countsBody([{ id: 1, unreadCount: 2 }], {
        unreadTotals: { tags: [{ id: 20, unreadCount: 2 }] },
      }),
    );

    expect(store.tagTree()[0].unreadCount).toBe(2);
  });

  it('patches unread into the feed rows it already holds', () => {
    settleAndAge([sub(1, 2), sub(2, 9)]);

    store.reloadCountsIfStale();
    ctrl.expectOne(countsUrl).flush(countsBody([{ id: 2, unreadCount: 3 }]));

    // Feed 1 is absent from the payload, so it has no unread entries.
    expect(store.subscriptions().find((subscription) => subscription.id === 1)?.unreadCount).toBe(
      0,
    );
    expect(store.subscriptions().find((subscription) => subscription.id === 2)?.unreadCount).toBe(
      3,
    );
  });

  it('patches entry counts from the counts-only tick', () => {
    settleAndAge([{ ...sub(1, 1, []), entryCount: 3 }]);

    store.reloadCountsIfStale();
    ctrl.expectOne(countsUrl).flush(countsBody([{ id: 1, unreadCount: 1, entryCount: 5 }]));

    expect(store.subscriptions()[0].entryCount).toBe(5);
  });

  it('keeps the same array identity when no count moved', () => {
    settleAndAge([sub(1, 2)]);
    const before = store.subscriptions();

    store.reloadCountsIfStale();
    ctrl
      .expectOne(countsUrl)
      .flush(countsBody([{ id: 1, unreadCount: 2 }], { favorites: 1, kept: 2, viewed: 3 }));

    // Nothing moved, so the array is not replaced and the derived signals do
    // not recompute (#720).
    expect(store.subscriptions()).toBe(before);
  });

  it('drops a response the user has overtaken by reading an entry', () => {
    settleAndAge([sub(1, 5)]);
    store.reloadCountsIfStale();
    const tick = ctrl.expectOne(countsUrl);

    store.markArticleRead(anEntry({ subscriptionId: 1 }));
    tick.flush(countsBody([{ id: 1, unreadCount: 5 }], { favorites: 9, kept: 9, viewed: 9 }));

    expect(store.subscriptions()[0].unreadCount).toBe(4);
    expect(store.favoritesCount()).toBe(1);
  });

  it('stands aside until a real load has resolved the store', () => {
    store.reloadCountsIfStale();
    ctrl.expectNone(countsUrl);
    expect(store.resolved()).toBe(false);
  });

  it('leaves a load in flight alone', () => {
    settleAndAge([sub(1, 1)]);
    store.load();
    const pendingLoad = ctrl.expectOne(list);
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);

    store.reloadCountsIfStale();
    ctrl.expectNone(countsUrl);
    expect(pendingLoad.cancelled).toBe(false);
    pendingLoad.flush(counts([sub(1, 4)], { unreadTotals: { allItems: 4 } }));
  });

  describe('markTargetRead', () => {
    const blueskySearch: SubscriptionDto = {
      ...sub(3, 2),
      social: { network: 'bluesky', accountId: 3, kind: 'search', query: 'angular' },
    };
    const blueskyProfile: SubscriptionDto = {
      ...sub(4, 4),
      social: { network: 'bluesky', accountId: null, kind: 'profile' },
    };
    const unreadTotals = {
      allItems: 41,
      forYou: 7,
      tags: [
        { id: 5, unreadCount: 12 },
        { id: 6, unreadCount: 9 },
      ],
      groups: { tags: 17, feeds: 23 },
      networks: [{ network: 'bluesky' as const, unreadCount: 13, profilesUnreadCount: 4 }],
    };

    const unreadByFeed = () =>
      store.subscriptions().map((subscription) => [subscription.id, subscription.unreadCount]);
    const tagUnread = (id: number) => store.tagNodeById().get(id)?.unreadCount;
    const bluesky = () => store.socialSections().find((section) => section.network === 'bluesky');

    beforeEach(() => {
      store.load();
      ctrl.expectOne(list).flush({
        ...counts(
          [sub(1, 3, [tag(5, 'News')]), sub(2, 6, [tag(6, 'Tech')]), blueskySearch, blueskyProfile],
          { unreadTotals, yourStream: { available: true, unreadCount: 3, entryCount: 30 } },
        ),
        socialAccounts: [
          { id: 3, network: 'bluesky', handle: '@alice.bsky.social', status: 'connected' },
        ],
      });
    });

    it('zeroes All items and nothing else', () => {
      store.markTargetRead({ scope: 'all' });

      expect(store.totalUnread()).toBe(0);
      expect(tagUnread(6)).toBe(9);
      expect(unreadByFeed()).toEqual([
        [1, 3],
        [2, 6],
        [3, 2],
        [4, 4],
      ]);
    });

    it("zeroes one feed's row and leaves All items to the server", () => {
      store.markTargetRead({ scope: 'feed', id: 1 });

      expect(unreadByFeed()).toEqual([
        [1, 0],
        [2, 6],
        [3, 2],
        [4, 4],
      ]);
      expect(store.totalUnread()).toBe(41);
    });

    it('zeroes one tag and leaves its sibling', () => {
      store.markTargetRead({ scope: 'tag', id: 5 });

      expect(tagUnread(5)).toBe(0);
      expect(tagUnread(6)).toBe(9);
      expect(unreadByFeed()).toEqual([
        [1, 3],
        [2, 6],
        [3, 2],
        [4, 4],
      ]);
    });

    it('zeroes one feed group', () => {
      store.markTargetRead({ scope: 'group', group: 'feeds' });

      expect(store.feedGroupCounts().feeds.unreadCount).toBe(0);
      expect(store.feedGroupCounts().tags.unreadCount).toBe(17);
    });

    it('zeroes a network, its profiles and its searches as the badge the list shows', () => {
      store.markTargetRead({ scope: 'network', network: 'bluesky' });
      expect(bluesky()?.unreadCount).toBe(0);
      expect(bluesky()?.groups.profile.unreadCount).toBe(4);

      store.markTargetRead({ scope: 'network', network: 'bluesky', feedKind: 'profile' });
      expect(bluesky()?.groups.profile.unreadCount).toBe(0);
      expect(bluesky()?.groups.search.unreadCount).toBe(2);

      store.markTargetRead({ scope: 'network', network: 'bluesky', feedKind: 'search' });
      expect(bluesky()?.groups.search.unreadCount).toBe(0);
      expect(bluesky()?.groups.search.subscriptions[0].unreadCount).toBe(0);
      expect(unreadByFeed()).toEqual([
        [1, 3],
        [2, 6],
        [3, 0],
        [4, 4],
      ]);
    });

    it('zeroes For you and Your stream', () => {
      store.markTargetRead({ scope: 'for-you' });
      store.markTargetRead({ scope: 'your-stream' });

      expect(store.forYouUnread()).toBe(0);
      expect(store.yourStream()).toEqual({ available: true, unreadCount: 0, entryCount: 30 });
      expect(store.totalUnread()).toBe(41);
    });

    it('leaves every badge as it was for a list the sidebar does not count', () => {
      const totalsBefore = store.unreadTotals();
      const rowsBefore = store.subscriptions();

      store.markTargetRead({ scope: 'search', term: 'x' });

      expect(store.unreadTotals()).toBe(totalsBefore);
      expect(store.subscriptions()).toBe(rowsBefore);
    });

    it('adopts a counts answer in flight after marking a list the sidebar does not count', () => {
      store.reloadCountsQuietly();
      const inFlight = ctrl.expectOne(countsUrl);

      store.markTargetRead({ scope: 'saved-search', id: 7 });
      inFlight.flush(countsBody([{ id: 1, unreadCount: 3 }], { unreadTotals: { allItems: 40 } }));

      expect(store.totalUnread()).toBe(40);
      ctrl.expectNone(countsUrl);
    });

    it('holds the poll back while the mark-read is out, but not the recount after it', () => {
      jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);

      store.markTargetRead({ scope: 'feed', id: 1 });
      store.reloadCountsIfStale();
      store.reloadQuietlyIfStale();
      ctrl.expectNone(countsUrl);
      ctrl.expectNone(list);

      store.reloadCountsQuietly();
      ctrl.expectOne(countsUrl).flush(countsBody([{ id: 1, unreadCount: 0 }]));
    });

    it('keeps a zeroed badge down against a counts answer sent before it', () => {
      store.reloadCountsQuietly();
      const sentBefore = ctrl.expectOne(countsUrl);

      store.markTargetRead({ scope: 'all' });
      sentBefore.flush(countsBody([{ id: 1, unreadCount: 3 }], { unreadTotals: { allItems: 41 } }));

      expect(store.totalUnread()).toBe(0);
      ctrl
        .expectOne(countsUrl)
        .flush(countsBody([{ id: 1, unreadCount: 0 }], { unreadTotals: { allItems: 0 } }));
      expect(store.totalUnread()).toBe(0);
    });
  });
});
