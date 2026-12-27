import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouteListForTest } from '../../../testing/list-context-testing';
import { bySurface } from '../feed-exclusions';
import { SubscriptionDto } from '../models';
import { Selection } from '../query/query';
import {
  buildTagTree,
  tagNodesById,
  untaggedSubscriptions,
} from '../state/subscription-derivations';
import { buildSocialSections, isSocialFeed } from '../state/social-sections';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { NO_UNREAD_TOTALS } from '../state/unread-totals';
import { VisibilitySwitchesStore } from '../state/visibility-switches.store';
import { makeSubscription } from '../testing/subscription.factory';
import { makeTag } from '../testing/tag.factory';
import { ListArrivals } from './list-arrivals.service';
import { ListHeading } from './list-heading.service';

describe('ListArrivals (#3297)', () => {
  const tech = makeTag(6, 'Tech');
  const unlisted = { ...makeTag(8, 'Unlisted'), includeInAllItems: false };
  const nested = { ...makeTag(7, 'Nested'), parentId: tech.id };
  const feeds = signal<SubscriptionDto[]>([]);
  const entryTotal = signal(0);

  function markOf(selection: Selection): number {
    TestBed.configureTestingModule({
      providers: [
        ListArrivals,
        ...provideRouteListForTest({}, signal(selection)),
        { provide: ListHeading, useValue: { entryTotal } },
        {
          provide: SubscriptionsStore,
          useValue: {
            subscriptions: feeds,
            tagNodeById: signal(
              tagNodesById(buildTagTree(feeds(), [tech, nested, unlisted], new Map())),
            ),
            untagged: signal(untaggedSubscriptions(feeds().filter((feed) => !isSocialFeed(feed)))),
            socialSections: signal(buildSocialSections(feeds(), [], NO_UNREAD_TOTALS)),
          },
        },
        {
          provide: VisibilitySwitchesStore,
          useValue: {
            switches: signal({
              tagsById: new Map([tech, nested, unlisted].map((tag) => [tag.id, tag])),
              excludedNetworks: bySurface(() => new Set()),
            }),
          },
        },
      ],
    });
    return TestBed.inject(ListArrivals).mark();
  }

  beforeEach(() => {
    entryTotal.set(57);
    feeds.set([
      makeSubscription({ id: 1, newestEntryId: 10 }),
      makeSubscription({ id: 2, newestEntryId: 20, tags: [{ ...tech, position: 0 }] }),
      makeSubscription({ id: 3, newestEntryId: 30, tags: [{ ...nested, position: 0 }] }),
      makeSubscription({
        id: 4,
        newestEntryId: 40,
        social: { network: 'bluesky', accountId: null, kind: 'profile' },
      }),
      makeSubscription({
        id: 5,
        newestEntryId: 50,
        social: { network: 'bluesky', accountId: 1, kind: 'home' },
      }),
      makeSubscription({ id: 6, newestEntryId: 60, includeInAllItems: false }),
      makeSubscription({ id: 7, newestEntryId: null }),
      makeSubscription({
        id: 8,
        newestEntryId: 45,
        social: { network: 'bluesky', accountId: 1, kind: 'search', query: 'rss' },
      }),
      makeSubscription({ id: 9, newestEntryId: 90, tags: [{ ...unlisted, position: 0 }] }),
    ]);
  });

  it.each<[string, number, Selection]>([
    [
      'All items, without the feeds left out by their own flag or a tag',
      50,
      { kind: 'all', unread: false },
    ],
    ['a feed', 10, { kind: 'subscription', id: 1, unread: true }],
    ['a tag, with the tags below it', 30, { kind: 'tag', id: 6, unread: false }],
    ['a network', 50, { kind: 'network', network: 'bluesky', unread: false }],
    [
      "a network's profiles",
      40,
      { kind: 'network', network: 'bluesky', feedKind: 'profile', unread: false },
    ],
    [
      "a network's searches",
      45,
      { kind: 'network', network: 'bluesky', feedKind: 'search', unread: false },
    ],
    ['the tagged feeds', 90, { kind: 'group', group: 'tags', unread: false }],
    ['the untagged feeds', 60, { kind: 'group', group: 'feeds', unread: false }],
  ])('is the newest post of %s', (_list, newestEntryId, selection) => {
    expect(markOf(selection)).toBe(newestEntryId);
  });

  it.each<[string, Selection]>([
    ['Favorites', { kind: 'favorites' }],
    ['Your stream', { kind: 'your-stream', unread: false }],
    ['a saved search', { kind: 'saved-search', id: 4, unread: false }],
  ])('is the total of %s', (_list, selection) => {
    expect(markOf(selection)).toBe(57);
  });

  it.each<[string, Selection]>([
    ['a feed without posts', { kind: 'subscription', id: 7, unread: false }],
    ['a tag the counts do not know yet', { kind: 'tag', id: 99, unread: false }],
    ['a network without feeds', { kind: 'network', network: 'lemmy', unread: false }],
  ])('is 0 for %s', (_list, selection) => {
    expect(markOf(selection)).toBe(0);
  });
});
