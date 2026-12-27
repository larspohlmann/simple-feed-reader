import { Injectable, computed, inject } from '@angular/core';
import { NetworkFeedKind, SocialNetworkName } from '../../core/social-network';
import { SubscriptionDto } from '../models';
import { BySelectionKind, bySelectionKind } from '../query/query';
import { ListContext } from '../state/list-context';
import { networkOf } from '../state/social-sections';
import {
  distinctFeedsOf,
  findNewestEntryId,
  taggedSubscriptions,
} from '../state/subscription-derivations';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { isVisibleIn } from '../state/visibility';
import { VisibilitySwitchesStore } from '../state/visibility-switches.store';
import { ListHeading } from './list-heading.service';

const NOT_DRAWN_FROM_FEEDS = () => null;

/** Tells when posts arrive in the open list, from the counts the sidebar already polls (#3297). */
@Injectable()
export class ListArrivals {
  private readonly selection = inject(ListContext).selection;
  private readonly heading = inject(ListHeading);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly switches = inject(VisibilitySwitchesStore).switches;

  private readonly feedsByKind: BySelectionKind<readonly SubscriptionDto[] | null> = {
    all: () => this.filterFeeds((feed) => isVisibleIn(feed, 'allItems', this.switches())),
    subscription: ({ id }) => this.filterFeeds((feed) => feed.id === id),
    tag: ({ id }) => {
      const node = this.subscriptions.tagNodeById().get(id);
      return node ? distinctFeedsOf(node) : [];
    },
    group: ({ group }) =>
      group === 'tags'
        ? taggedSubscriptions(this.subscriptions.subscriptions())
        : this.subscriptions.untagged(),
    network: ({ network, feedKind }) =>
      feedKind
        ? this.feedsOfKind(network, feedKind)
        : this.filterFeeds((feed) => networkOf(feed) === network),
    favorites: NOT_DRAWN_FROM_FEEDS,
    kept: NOT_DRAWN_FROM_FEEDS,
    labeled: NOT_DRAWN_FROM_FEEDS,
    shared: NOT_DRAWN_FROM_FEEDS,
    liked: NOT_DRAWN_FROM_FEEDS,
    viewed: NOT_DRAWN_FROM_FEEDS,
    'for-you': NOT_DRAWN_FROM_FEEDS,
    'your-stream': NOT_DRAWN_FROM_FEEDS,
    trending: NOT_DRAWN_FROM_FEEDS,
    notifications: NOT_DRAWN_FROM_FEEDS,
    'saved-searches': NOT_DRAWN_FROM_FEEDS,
    'saved-search': NOT_DRAWN_FROM_FEEDS,
    'trending-story': NOT_DRAWN_FROM_FEEDS,
    search: NOT_DRAWN_FROM_FEEDS,
  };

  /** 0 until the counts have loaded. For feeds the newest post id, as a feed's count stands still at its cap. */
  readonly mark = computed(() => {
    const feeds = bySelectionKind(this.feedsByKind, this.selection());
    return feeds === null ? this.heading.entryTotal() : findNewestEntryId(feeds);
  });

  private filterFeeds(belongs: (feed: SubscriptionDto) => boolean): readonly SubscriptionDto[] {
    return this.subscriptions.subscriptions().filter(belongs);
  }

  private feedsOfKind(
    network: SocialNetworkName,
    kind: NetworkFeedKind,
  ): readonly SubscriptionDto[] {
    const section = this.subscriptions.socialSections().find((each) => each.network === network);
    return section?.groups[kind].subscriptions ?? [];
  }
}
