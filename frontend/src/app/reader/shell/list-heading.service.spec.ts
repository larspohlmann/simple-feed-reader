import { inject, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { LanguageService } from '../../core/i18n/language.service';
import { SubscriptionDto, TagDto } from '../models';
import { FilteredSelection, Selection, SelectionOf } from '../query/query';
import { ReadingLayoutService } from '../reading-layout.service';
import { EntriesStore } from '../state/entries.store';
import { RecommendationsService } from '../state/recommendations.service';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { VisibilitySwitchesStore } from '../state/visibility-switches.store';
import { tagsById } from '../state/tag-ancestry';
import { VisibilitySwitches } from '../state/visibility';
import { makeTag } from '../testing/tag.factory';
import { INCLUDED_EVERYWHERE } from '../tag-inclusion';
import { SocialSection, buildSocialSections, socialFeedGroup } from '../state/social-sections';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { SubscriptionRows } from '../state/subscription-rows';
import { TagNode, countDescendants, tagNodesById } from '../state/subscription-derivations';
import { NO_UNREAD_TOTALS, UnreadTotals } from '../state/unread-totals';
import { aStory, aStoryArticle, aStoryCard } from '../../../testing/entry-testing';
import { makeNetworkSavedFeed, makeSubscription } from '../testing/subscription.factory';
import { TrendingBuiltAt } from '../trending/trending-built-at';
import { TrendingWindowService } from '../trending/trending-window.service';
import { ListHeading } from './list-heading.service';
import { ForYouCountStore } from '../state/for-you-count.store';
import { YourStreamCountStore } from '../state/your-stream-count.store';
import {
  provideFeatureCountStubs,
  stubForYouCount,
  stubYourStreamCount,
} from '../../../testing/feature-count-testing';
import { ListContext } from '../state/list-context';
import { StoryUnreadStore } from '../state/story-unread.store';
import { OpenStory } from '../state/open-story';
import { StoryCard } from '../trending/trending.models';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { TestListContext } from '../../../testing/list-context-testing';
import { aLabelTally, heldLabels } from '../../../testing/label-testing';
import { LabelsStore } from '../labels/labels.store';

const home = (accountId: number, over: Partial<SubscriptionDto> = {}): SubscriptionDto =>
  makeSubscription({
    id: accountId,
    title: 'Home',
    social: { network: 'bluesky', accountId, kind: 'home' },
    ...over,
  });

function headingFor(subscription: SubscriptionDto, sections: SocialSection[]): string {
  return listHeadingFor(subscription, sections).title();
}

function listHeadingFor(subscription: SubscriptionDto, sections: SocialSection[]): ListHeading {
  const selection: Selection = { kind: 'subscription', id: subscription.id, unread: true };
  TestBed.configureTestingModule({
    imports: [provideTranslocoTesting()],
    providers: [
      ListHeading,
      {
        provide: SubscriptionsStore,
        useFactory: () => {
          const rows = inject(SubscriptionRows);
          rows.stored.set([subscription]);
          return { subscriptions: rows.all, socialSections: signal(sections) };
        },
      },
      { provide: LanguageService, useValue: { lang: signal('en') } },
      {
        provide: ListContext,
        useValue: new TestListContext({} as EntriesStore, signal(selection)),
      },
      { provide: OpenStory, useValue: {} },
      { provide: FollowedStoriesStore, useValue: {} },
      { provide: RecommendationsService, useValue: {} },
      { provide: SavedSearchesStore, useValue: {} },
      { provide: VisibilitySwitchesStore, useValue: {} },
      { provide: TrendingWindowService, useValue: { window: signal('day') } },
      { provide: ReadingLayoutService, useValue: { mode: signal('magazine') } },
      { provide: LabelsStore, useValue: {} },
      provideFeatureCountStubs(),
    ],
  });
  return TestBed.inject(ListHeading);
}

const accountsOf = (...handles: string[]): SocialSection => ({
  network: 'bluesky',
  networkAccounts: [],
  groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
  unreadCount: 0,
  entryCount: 0,
  saved: null,
  showsHandles: handles.length > 1,
  accounts: handles.map((handle, index) => ({
    accountId: index + 1,
    handle,
    subscriptions: [home(index + 1)],
  })),
});

describe('ListHeading for a Home timeline', () => {
  it('reads Home through i18n, not the backend title', () => {
    expect(headingFor(home(1), [accountsOf('@alice.bsky.social')])).toBe('Home@bsky');
  });

  it('says whose Home it is when the network has several accounts', () => {
    expect(headingFor(home(2), [accountsOf('@alice.bsky.social', '@work.bsky.social')])).toBe(
      'Home@bsky · @work.bsky.social',
    );
  });

  it('keeps a renamed Home under its own name', () => {
    const renamed = home(1, { title: 'Main', customTitle: 'Main' });

    expect(headingFor(renamed, [accountsOf('@a', '@b')])).toBe('Main');
  });
});

describe('ListHeading feed intro for a Home timeline', () => {
  const site = { siteUrl: 'https://bsky.app' };

  it('names an unrenamed Home through i18n, as the heading does', () => {
    const heading = listHeadingFor(home(1, site), [accountsOf('@alice.bsky.social')]);

    expect(heading.feedIntroTitle()).toBe('Home@bsky');
  });

  it('keeps a renamed Home under its own name', () => {
    const renamed = home(1, { ...site, title: 'Main', customTitle: 'Main' });

    expect(listHeadingFor(renamed, [accountsOf('@a')]).feedIntroTitle()).toBe('Main');
  });
});

describe("ListHeading for a network's combined view", () => {
  const subscriptions: SubscriptionDto[] = [
    home(1, { unreadCount: 3, entryCount: 30, includeInAllItems: false }),
    makeSubscription({
      id: 2,
      unreadCount: 4,
      entryCount: 40,
      social: { network: 'bluesky', accountId: null, kind: 'profile' },
    }),
    makeSubscription({
      id: 3,
      unreadCount: 9,
      entryCount: 90,
      social: { network: 'mastodon', accountId: null, kind: 'profile' },
    }),
    makeSubscription({ id: 4, unreadCount: 20, entryCount: 200 }),
    makeSubscription({
      id: 5,
      unreadCount: 5,
      entryCount: 50,
      social: { network: 'mastodon', accountId: 7, kind: 'home' },
    }),
    makeSubscription({
      id: 6,
      unreadCount: 6,
      entryCount: 60,
      social: { network: 'bluesky', accountId: 1, kind: 'search', query: 'rss' },
    }),
  ];

  const NETWORK_TOTALS: UnreadTotals = {
    ...NO_UNREAD_TOTALS,
    networks: new Map([
      ['bluesky', 13],
      ['mastodon', 14],
    ]),
    networkProfiles: new Map([
      ['bluesky', 4],
      ['mastodon', 9],
    ]),
  };

  function networkHeading(
    unread: boolean,
    selected: Partial<Pick<SelectionOf<'network'>, 'network' | 'feedKind'>> = {},
  ): ListHeading {
    const selection: Selection = {
      kind: 'network',
      unread,
      network: 'bluesky',
      ...selected,
    };
    return headingWith(selection, {
      subscriptions: signal(subscriptions),
      socialSections: signal(buildSocialSections(subscriptions, [], NETWORK_TOTALS)),
    });
  }

  it('names the tab after the list title', () => {
    expect(networkHeading(true).tabTitle()).toBe('Bluesky');
  });

  it('heads the notifications list Notifications, beside the network logo', () => {
    const heading = headingWith({ kind: 'notifications', network: 'bluesky' }, {});

    expect(heading.title()).toBe('Notifications');
  });

  it("names the notifications' network in the tab, which shows no logo", () => {
    const heading = headingWith({ kind: 'notifications', network: 'mastodon' }, {});

    expect(heading.tabTitle()).toBe('Mastodon · Notifications');
  });

  it('is titled by the network', () => {
    expect(networkHeading(true).title()).toBe('Bluesky');
  });

  it("counts the unread of the network's feeds, excluded ones included", () => {
    expect(networkHeading(true).titleCount()).toEqual({ value: 13, counts: 'unread' });
  });

  it("counts every post of the network's feeds under All posts", () => {
    expect(networkHeading(false).titleCount()).toEqual({ value: 130, counts: 'items' });
  });

  it("titles a network's profile feeds as Feeds", () => {
    const heading = networkHeading(true, { network: 'mastodon', feedKind: 'profile' });

    expect(heading.title()).toBe('Mastodon · Feeds');
  });

  it('titles a Lemmy profile group as Communities', () => {
    const heading = networkHeading(true, { network: 'lemmy', feedKind: 'profile' });

    expect(heading.title()).toBe('Lemmy · Communities');
  });

  it("counts only the network's profile feeds when narrowed to them", () => {
    const selected = { network: 'mastodon', feedKind: 'profile' } as const;

    expect(networkHeading(true, selected).titleCount()).toEqual({ value: 9, counts: 'unread' });
  });

  it("titles a network's search feeds as Searches", () => {
    const heading = networkHeading(true, { feedKind: 'search' });

    expect(heading.title()).toBe('Bluesky · Searches');
  });

  it("counts only the unread of the network's search feeds when narrowed to them", () => {
    expect(networkHeading(true, { feedKind: 'search' }).titleCount()).toEqual({
      value: 6,
      counts: 'unread',
    });
  });

  it("counts only the posts of the network's search feeds under All posts", () => {
    expect(networkHeading(false, { feedKind: 'search' }).titleCount()).toEqual({
      value: 60,
      counts: 'items',
    });
  });
});

describe("ListHeading for a feed group's combined view", () => {
  const subscriptions: SubscriptionDto[] = [
    makeSubscription({
      id: 1,
      entryCount: 10,
      tags: [
        {
          id: 5,
          name: 'News',
          color: null,
          icon: null,
          position: 0,
          parentId: null,
          ...INCLUDED_EVERYWHERE,
        },
      ],
    }),
    makeSubscription({
      id: 2,
      entryCount: 20,
      tags: [
        {
          id: 6,
          name: 'Tech',
          color: null,
          icon: null,
          position: 1,
          parentId: null,
          ...INCLUDED_EVERYWHERE,
        },
      ],
    }),
    makeSubscription({ id: 3, entryCount: 300 }),
  ];

  const GROUP_TOTALS: UnreadTotals = { ...NO_UNREAD_TOTALS, groups: { tags: 4, feeds: 9 } };

  function groupHeading(unread: boolean, group: 'tags' | 'feeds'): ListHeading {
    return headingWith(
      { kind: 'group', unread, group },
      {
        subscriptions: signal(subscriptions),
        feedGroupCounts: signal({
          tags: { unreadCount: GROUP_TOTALS.groups.tags, entryCount: 30 },
          feeds: { unreadCount: GROUP_TOTALS.groups.feeds, entryCount: 300 },
        }),
      },
    );
  }

  it('is titled by the section', () => {
    expect(groupHeading(true, 'feeds').title()).toBe('Feeds');
  });

  it("counts the section's unread under Unread", () => {
    expect(groupHeading(true, 'tags').titleCount()).toEqual({ value: 4, counts: 'unread' });
  });

  it("counts the section's posts under All posts", () => {
    expect(groupHeading(false, 'tags').titleCount()).toEqual({ value: 30, counts: 'items' });
  });
});

/** A ListHeading over one combined view: only the selection and the store stub differ between views. */
function headingWith(
  selection: Selection,
  subscriptionsStore: object,
  switches: VisibilitySwitches = NO_SWITCHES,
): ListHeading {
  TestBed.configureTestingModule({
    imports: [provideTranslocoTesting()],
    providers: [
      ListHeading,
      { provide: SubscriptionsStore, useValue: subscriptionsStore },
      { provide: LanguageService, useValue: { lang: signal('en') } },
      {
        provide: ListContext,
        useValue: new TestListContext({} as EntriesStore, signal(selection)),
      },
      { provide: OpenStory, useValue: {} },
      { provide: FollowedStoriesStore, useValue: {} },
      { provide: RecommendationsService, useValue: {} },
      { provide: SavedSearchesStore, useValue: {} },
      { provide: VisibilitySwitchesStore, useValue: { switches: signal(switches) } },
      { provide: TrendingWindowService, useValue: { window: signal('day') } },
      { provide: ReadingLayoutService, useValue: { mode: signal('magazine') } },
      { provide: LabelsStore, useValue: {} },
      provideFeatureCountStubs(),
    ],
  });
  return TestBed.inject(ListHeading);
}

const NO_SWITCHES: VisibilitySwitches = {
  tagsById: new Map(),
  excludedNetworks: {
    allItems: new Set(),
    forYou: new Set(),
    yourStream: new Set(),
    savedSearches: new Set(),
    trending: new Set(),
  },
};

describe('ListHeading for All items', () => {
  it('counts only the posts of feeds the switches leave in', () => {
    const tech = makeTag(6, 'Tech', { includeInAllItems: false });
    const heading = headingWith(
      { kind: 'all', unread: false },
      {
        totalUnread: signal(0),
        subscriptions: signal([
          makeSubscription({ id: 1, entryCount: 10 }),
          makeSubscription({ id: 2, entryCount: 20, tags: [tech] }),
        ]),
      },
      { ...NO_SWITCHES, tagsById: tagsById([tech]) },
    );

    expect(heading.titleCount()).toEqual({ value: 10, counts: 'items' });
  });
});

describe('ListHeading for a child tag (#1736)', () => {
  const tagOf = (id: number, name: string, parentId: number | null): TagDto => ({
    id,
    name,
    color: null,
    icon: null,
    position: 0,
    parentId,
    ...INCLUDED_EVERYWHERE,
  });
  const nodeOf = (tag: TagDto, children: TagNode[] = []): TagNode => ({
    tag,
    subscriptions: [],
    children,
    unreadCount: 0,
    entryCount: 0,
    descendantCount: countDescendants(children),
  });

  it('finds a child tag that only appears inside its parent node', () => {
    const tree = [nodeOf(tagOf(1, 'Reading', null), [nodeOf(tagOf(2, 'Long reads', 1))])];
    const selection: Selection = { kind: 'tag', id: 2, unread: true };

    const heading = headingWith(selection, { tagNodeById: signal(tagNodesById(tree)) });

    expect(heading.selectedTag()?.name).toBe('Long reads');
  });
});

describe('ListHeading for Your stream (#2582)', () => {
  const streamHeading = (unread: boolean) => {
    const yourStream = stubYourStreamCount();
    yourStream.tally.set({ available: true, unreadCount: 2, entryCount: 9 });
    TestBed.overrideProvider(YourStreamCountStore, { useValue: yourStream });
    return headingWith({ kind: 'your-stream', unread }, {});
  };

  it('is titled Your stream', () => {
    expect(streamHeading(false).title()).toBe('Your stream');
  });

  it('counts the unread entries behind the unread switch', () => {
    expect(streamHeading(true).titleCount()).toEqual({ value: 2, counts: 'unread' });
  });

  it('counts every entry with the switch off', () => {
    expect(streamHeading(false).titleCount()).toEqual({ value: 9, counts: 'items' });
  });
});

describe('ListHeading for For you', () => {
  it('counts the unread picks behind the unread switch', () => {
    const forYou = stubForYouCount();
    forYou.unread.set(4);
    TestBed.overrideProvider(ForYouCountStore, { useValue: forYou });
    TestBed.overrideProvider(RecommendationsService, {
      useValue: { forYouTotal: signal(20) },
    });

    const heading = headingWith({ kind: 'for-you', unread: true }, {});

    expect(heading.titleCount()).toEqual({ value: 4, counts: 'unread' });
  });
});

describe('ListHeading for the Shared list (#2007)', () => {
  const sharedHeading = () => headingWith({ kind: 'shared' }, { sharedCount: signal(3) });

  it('is titled Shared', () => {
    expect(sharedHeading().title()).toBe('Shared');
  });

  it('counts the shared entries', () => {
    expect(sharedHeading().titleCount()).toEqual({ value: 3, counts: 'items' });
  });
});

describe('ListHeading for a Favorites or Kept label (#2581)', () => {
  const work = aLabelTally({ id: 3, favoriteCount: 3, keptCount: 1, articleCount: 4 });
  const collectionCounts = { favoritesCount: signal(42), keptCount: signal(7) };

  function labelledHeading(selection: Selection, loaded = true): ListHeading {
    TestBed.overrideProvider(LabelsStore, {
      useValue: {
        loaded: signal(loaded),
        ...heldLabels(signal([work])),
        unlabeled: signal({ favoriteCount: 5, keptCount: 2 }),
      },
    });
    return headingWith(selection, collectionCounts);
  }

  it('names and counts the label inside Favorites', () => {
    const heading = labelledHeading({ kind: 'favorites', label: 3 });

    expect(heading.title()).toBe('Work');
    expect(heading.tabTitle()).toBe('Work');
    expect(heading.titleCount()).toEqual({ value: 3, counts: 'items' });
  });

  it('counts the same label by its kept tally inside Kept', () => {
    expect(labelledHeading({ kind: 'kept', label: 3 }).titleCount()).toEqual({
      value: 1,
      counts: 'items',
    });
  });

  it('names and counts the posts without a label', () => {
    const heading = labelledHeading({ kind: 'favorites', label: 'unlabeled' });

    expect(heading.title()).toBe('Unlabeled');
    expect(heading.titleCount()).toEqual({ value: 5, counts: 'items' });
  });

  it('shows the collection count for Unlabeled until the tallies have loaded', () => {
    const heading = labelledHeading({ kind: 'favorites', label: 'unlabeled' }, false);

    expect(heading.title()).toBe('Favorites');
    expect(heading.titleCount()).toEqual({ value: 42, counts: 'items' });
  });

  it('falls back to the whole collection for a label that no longer exists', () => {
    const heading = labelledHeading({ kind: 'kept', label: 99 });

    expect(heading.title()).toBe('Kept');
    expect(heading.titleCount()).toEqual({ value: 7, counts: 'items' });
  });

  it('heads the whole collection when no label is chosen', () => {
    const heading = labelledHeading({ kind: 'favorites' });

    expect(heading.title()).toBe('Favorites');
    expect(heading.titleCount()).toEqual({ value: 42, counts: 'items' });
  });

  it("leads with the label's own icon and colour (#2652)", () => {
    TestBed.overrideProvider(LabelsStore, {
      useValue: {
        loaded: signal(true),
        ...heldLabels(signal([{ ...work, icon: 'rocket', color: '#ff0000' }])),
        unlabeled: signal({ favoriteCount: 5, keptCount: 2 }),
      },
    });

    expect(headingWith({ kind: 'kept', label: 3 }, collectionCounts).titleLabel()).toEqual({
      icon: 'rocket',
      color: '#ff0000',
    });
  });

  it('leads Unlabeled with the label_off glyph its sidebar row shows (#2652)', () => {
    expect(labelledHeading({ kind: 'kept', label: 'unlabeled' }).titleLabel()).toEqual({
      icon: 'label_off',
      color: null,
    });
  });

  it.each<[string, Selection]>([
    ['the whole collection', { kind: 'kept' }],
    ['a label that no longer exists', { kind: 'kept', label: 99 }],
    ['a list that sorts no labels', { kind: 'all', unread: false }],
  ])('leaves the collection icon for %s (#2652)', (_case, selection) => {
    expect(labelledHeading(selection).titleLabel()).toBeNull();
  });
});

describe('ListHeading for the labelled articles (#3215)', () => {
  const work = aLabelTally({
    id: 3,
    favoriteCount: 3,
    keptCount: 1,
    articleCount: 6,
    unreadCount: 2,
    color: '#ff0000',
    icon: 'rocket',
  });

  function labeledHeading(selection: SelectionOf<'labeled'>): ListHeading {
    TestBed.overrideProvider(LabelsStore, {
      useValue: {
        loaded: signal(true),
        ...heldLabels(signal([work])),
        unlabeled: signal({ favoriteCount: 5, keptCount: 2 }),
        labeledCount: signal(11),
        unreadLabeledCount: signal(5),
      },
    });
    return headingWith(selection, {});
  }

  it('is titled Labels and counts every labelled article', () => {
    const heading = labeledHeading({ kind: 'labeled', unread: false });

    expect(heading.title()).toBe('Labels');
    expect(heading.titleCount()).toEqual({ value: 11, counts: 'items' });
    expect(heading.titleLabel()).toBeNull();
  });

  it('takes the name, glyph and article count of the label it is narrowed to', () => {
    const heading = labeledHeading({ kind: 'labeled', unread: false, label: 3 });

    expect(heading.title()).toBe('Work');
    expect(heading.titleCount()).toEqual({ value: 6, counts: 'items' });
    expect(heading.titleLabel()).toEqual({ icon: 'rocket', color: '#ff0000' });
  });

  it.each<[string, number, SelectionOf<'labeled'>]>([
    ['all labels', 5, { kind: 'labeled', unread: true }],
    ['one label', 2, { kind: 'labeled', unread: true, label: 3 }],
    ['a label that no longer exists', 5, { kind: 'labeled', unread: true, label: 99 }],
  ])('counts the unread posts of %s with the switch on (#3228)', (_case, value, selection) => {
    expect(labeledHeading(selection).titleCount()).toEqual({ value, counts: 'unread' });
  });

  it('heads the whole list for a label that no longer exists', () => {
    const heading = labeledHeading({ kind: 'labeled', unread: false, label: 99 });

    expect(heading.title()).toBe('Labels');
    expect(heading.titleCount()).toEqual({ value: 11, counts: 'items' });
  });
});

describe('ListHeading entryTotal (#3295)', () => {
  const work = aLabelTally({
    id: 3,
    favoriteCount: 82,
    keptCount: 84,
    articleCount: 86,
    unreadCount: 1,
  });
  const savedSearch = (id: number, memberCount: number) => ({ id, unreadCount: 1, memberCount });
  const tag = makeTag(6, 'Tech');
  const tagNode: TagNode = {
    tag,
    subscriptions: [],
    children: [],
    unreadCount: 1,
    entryCount: 40,
    descendantCount: 0,
  };
  const bluesky: SocialSection = {
    ...accountsOf('@alice.bsky.social'),
    unreadCount: 1,
    entryCount: 50,
    groups: {
      search: socialFeedGroup([], 0),
      profile: { ...socialFeedGroup([], 1), entryCount: 51 },
    },
  };
  const loadedCounts = {
    totalUnread: signal(1),
    subscriptions: signal([
      makeSubscription({ id: 1, unreadCount: 1, entryCount: 10 }),
      makeSubscription({ id: 2, unreadCount: 1, entryCount: 20 }),
    ]),
    tagNodeById: signal(new Map([[tag.id, tagNode]])),
    socialSections: signal([bluesky]),
    feedGroupCounts: signal({
      tags: { unreadCount: 1, entryCount: 60 },
      feeds: { unreadCount: 1, entryCount: 61 },
    }),
    favoritesCount: signal(81),
    keptCount: signal(83),
    sharedCount: signal(71),
    likedCount: signal(72),
    viewedCount: signal(73),
  };

  function entryTotalOf(selection: Selection, labelsLoaded = true): number {
    const yourStream = stubYourStreamCount();
    yourStream.tally.set({ available: true, unreadCount: 1, entryCount: 9 });
    TestBed.overrideProvider(YourStreamCountStore, { useValue: yourStream });
    TestBed.overrideProvider(SavedSearchesStore, {
      useValue: { savedSearches: signal([savedSearch(4, 5), savedSearch(5, 7)]) },
    });
    TestBed.overrideProvider(LabelsStore, {
      useValue: {
        loaded: signal(labelsLoaded),
        ...heldLabels(signal(labelsLoaded ? [work] : [])),
        unlabeled: signal({ favoriteCount: 87, keptCount: 88 }),
        labeledCount: signal(labelsLoaded ? 85 : 0),
        unreadLabeledCount: signal(1),
      },
    });
    return headingWith(selection, loadedCounts).entryTotal();
  }

  const filtered: [string, number, FilteredSelection][] = [
    ['all items', 30, { kind: 'all', unread: false }],
    ['a tag', 40, { kind: 'tag', id: 6, unread: false }],
    ['a feed', 20, { kind: 'subscription', id: 2, unread: false }],
    ['a network', 50, { kind: 'network', network: 'bluesky', unread: false }],
    [
      "a network's profiles",
      51,
      { kind: 'network', network: 'bluesky', feedKind: 'profile', unread: false },
    ],
    ['a group', 61, { kind: 'group', group: 'feeds', unread: false }],
    ['all labels', 85, { kind: 'labeled', unread: false }],
    ['one label', 86, { kind: 'labeled', label: 3, unread: false }],
    ['Your stream', 9, { kind: 'your-stream', unread: false }],
    ['the saved searches', 12, { kind: 'saved-searches', unread: false }],
    ['one saved search', 7, { kind: 'saved-search', id: 5, unread: false }],
  ];

  it.each(filtered)('counts every post of %s', (_list, total, selection) => {
    expect(entryTotalOf(selection)).toBe(total);
  });

  it.each(filtered)('counts the read posts of %s under Only unread', (_list, total, selection) => {
    expect(entryTotalOf({ ...selection, unread: true })).toBe(total);
  });

  it.each<[string, number, Selection]>([
    ['Favorites', 81, { kind: 'favorites' }],
    ['a label in Favorites', 82, { kind: 'favorites', label: 3 }],
    ['Favorites without a label', 87, { kind: 'favorites', label: 'unlabeled' }],
    ['Kept', 83, { kind: 'kept' }],
    ['a label in Kept', 84, { kind: 'kept', label: 3 }],
    ['Kept without a label', 88, { kind: 'kept', label: 'unlabeled' }],
    ['Shared', 71, { kind: 'shared' }],
    ['Liked', 72, { kind: 'liked' }],
    ['Viewed', 73, { kind: 'viewed' }],
  ])('counts every post of %s', (_list, total, selection) => {
    expect(entryTotalOf(selection)).toBe(total);
  });

  it.each<[string, Selection]>([
    ['a label in Favorites', { kind: 'favorites', label: 3 }],
    ['Kept without a label', { kind: 'kept', label: 'unlabeled' }],
    ['one label', { kind: 'labeled', unread: false, label: 3 }],
  ])('is 0 for %s until the tallies have loaded, not the whole collection', (_list, selection) => {
    expect(entryTotalOf(selection, false)).toBe(0);
  });

  it('counts the whole of Favorites before the label tallies have loaded', () => {
    expect(entryTotalOf({ kind: 'favorites' }, false)).toBe(81);
  });

  it('is 0 for a feed until the subscriptions have loaded', () => {
    const heading = headingWith(
      { kind: 'subscription', id: 2, unread: false },
      { subscriptions: signal([]) },
    );

    expect(heading.entryTotal()).toBe(0);
  });
});

describe('ListHeading for the Trending list (#2017)', () => {
  const storyOfThree = (id: number) =>
    aStory({
      id,
      articles: [1, 2, 3].map((position) => aStoryArticle({ id: id * 10 + position })),
    });
  const trendingHeading = (window: 'day' | 'week' = 'day') => {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ListHeading,
        { provide: SubscriptionsStore, useValue: {} },
        { provide: LanguageService, useValue: { lang: signal('en') } },
        {
          provide: ListContext,
          useValue: new TestListContext(
            { items: signal([storyOfThree(1), storyOfThree(2)]) } as unknown as EntriesStore,
            signal<Selection>({ kind: 'trending', window }),
          ),
        },
        { provide: OpenStory, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: RecommendationsService, useValue: {} },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: VisibilitySwitchesStore, useValue: {} },
        { provide: TrendingWindowService, useValue: { window: signal('day') } },
        { provide: ReadingLayoutService, useValue: { mode: signal('magazine') } },
        { provide: LabelsStore, useValue: {} },
        provideFeatureCountStubs(),
      ],
    });
    return TestBed.inject(ListHeading);
  };

  it('names the 24 h window in its title (#2326)', () => {
    expect(trendingHeading('day').title()).toBe('Trending · 24 h');
  });

  it('names the 7 day window in its title (#2326)', () => {
    expect(trendingHeading('week').title()).toBe('Trending · 7 days');
  });

  it('counts each story once, however many articles it holds (#2328)', () => {
    expect(trendingHeading().titleCount()).toEqual({ value: 2, counts: 'items' });
  });
});

describe('ListHeading last refreshed on Trending (#2264)', () => {
  function trendingHeading(window: 'day' | 'week'): ListHeading {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ListHeading,
        { provide: TrendingWindowService, useValue: { window: signal(window) } },
        { provide: SubscriptionsStore, useValue: {} },
        { provide: LanguageService, useValue: { lang: signal('en') } },
        {
          provide: ListContext,
          useValue: new TestListContext(
            {} as EntriesStore,
            signal<Selection>({ kind: 'trending', window: 'day' }),
          ),
        },
        { provide: OpenStory, useValue: {} },
        { provide: FollowedStoriesStore, useValue: {} },
        { provide: RecommendationsService, useValue: {} },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: VisibilitySwitchesStore, useValue: {} },
        { provide: ReadingLayoutService, useValue: { mode: signal('magazine') } },
        { provide: LabelsStore, useValue: {} },
        provideFeatureCountStubs(),
      ],
    });
    return TestBed.inject(ListHeading);
  }

  it('reads the build time of the window on screen', () => {
    const heading = trendingHeading('week');
    const builtAt = TestBed.inject(TrendingBuiltAt);
    builtAt.record('day', '2026-11-16T07:30:00+00:00');
    builtAt.record('week', '2026-11-16T07:00:00+00:00');

    expect(heading.lastRefreshed()).toBe('2026-11-16T07:00:00+00:00');
  });

  it('has nothing to say before the window was loaded', () => {
    expect(trendingHeading('day').lastRefreshed()).toBeNull();
  });
});

describe("ListHeading over a Trending story's list (#2329)", () => {
  const story = (unread: boolean): Selection => ({ kind: 'trending-story', id: 42, unread });

  function storyHeading(
    selection: Selection,
    openStory: Partial<OpenStory>,
    followed: { headline: string } | null = null,
  ): ListHeading {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ListHeading,
        {
          provide: ListContext,
          useValue: new TestListContext({} as EntriesStore, signal(selection)),
        },
        { provide: OpenStory, useValue: openStory },
        { provide: FollowedStoriesStore, useValue: { byId: () => followed } },
        { provide: SubscriptionsStore, useValue: {} },
        { provide: LanguageService, useValue: { lang: signal('en') } },
        { provide: RecommendationsService, useValue: {} },
        { provide: SavedSearchesStore, useValue: {} },
        { provide: VisibilitySwitchesStore, useValue: {} },
        { provide: TrendingWindowService, useValue: { window: signal('day') } },
        { provide: ReadingLayoutService, useValue: { mode: signal('magazine') } },
        { provide: LabelsStore, useValue: {} },
        provideFeatureCountStubs(),
      ],
    });
    return TestBed.inject(ListHeading);
  }

  const aCard = (title: string): StoryCard => aStoryCard({ id: 42, title, outletCount: 1 });

  it("titles the list with the story's page title, else its followed headline, else Story", () => {
    expect(
      storyHeading(story(false), {
        cardOf: () => aCard('Harbour strike'),
        memberCountOf: () => 31,
      }).title(),
    ).toBe('Harbour strike');
    TestBed.resetTestingModule();
    expect(
      storyHeading(
        story(false),
        { cardOf: () => null, memberCountOf: () => 31 },
        { headline: 'Port closed' },
      ).title(),
    ).toBe('Port closed');
    TestBed.resetTestingModule();
    expect(
      storyHeading(story(false), { cardOf: () => null, memberCountOf: () => null }).title(),
    ).toBe('Story');
  });

  it("counts every row of the story from the server's member count, not the page loaded", () => {
    const heading = storyHeading(story(false), { cardOf: () => null, memberCountOf: () => 31 });

    expect(heading.titleCount()).toEqual({ value: 31, counts: 'items' });
  });

  it('counts the unread rows under Only unread', () => {
    const heading = storyHeading(story(true), { cardOf: () => null, memberCountOf: () => 31 });
    TestBed.inject(StoryUnreadStore).adoptListed(
      42,
      Array.from({ length: 12 }, (_, index) => index + 1),
    );

    expect(heading.titleCount()).toEqual({ value: 12, counts: 'unread' });
  });

  it("the story header's unread count drops when an entry of the story is read", () => {
    const heading = storyHeading(story(true), { cardOf: () => null, memberCountOf: () => 31 });
    const storyUnread = TestBed.inject(StoryUnreadStore);
    storyUnread.adoptListed(42, [1, 2]);
    storyUnread.markEntriesRead([1]);

    expect(heading.titleCount()).toEqual({ value: 1, counts: 'unread' });
  });
});

describe('ListHeading feed intro for Saved articles', () => {
  const savedArticles = makeSubscription({ id: 9, title: 'Saved articles', sourceFormat: 'saved' });

  it('explains the Saved articles feed although it has no image or site', () => {
    const heading = listHeadingFor(savedArticles, []);

    expect(heading.feedIntroSubscription()).toEqual(savedArticles);
    expect(heading.feedIntroDescription()).toBe(
      'Web pages you opened here and marked favourite or keep, and your favourite and kept posts from feeds you unsubscribed from.',
    );
  });

  it('leaves a Saved from Bluesky feed without an intro', () => {
    const savedFromBluesky = makeNetworkSavedFeed('bluesky', { id: 10 });

    const heading = listHeadingFor(savedFromBluesky, []);

    expect(heading.feedIntroSubscription()).toBeNull();
    expect(heading.feedIntroDescription()).toBeNull();
  });

  it('keeps the feed own description for an ordinary feed', () => {
    const heading = listHeadingFor(makeSubscription({ description: 'About the feed' }), []);

    expect(heading.feedIntroDescription()).toBe('About the feed');
  });
});
