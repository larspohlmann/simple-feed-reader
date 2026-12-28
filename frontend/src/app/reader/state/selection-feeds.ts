import { Injectable, inject } from '@angular/core';
import { NetworkFeedKind, SocialNetworkName } from '../../core/social-network';
import { SubscriptionDto } from '../models';
import { BySelectionKind, Selection, bySelectionKind } from '../query/query';
import { networkOf } from './social-sections';
import { distinctFeedsOf, taggedSubscriptions } from './subscription-derivations';
import { SubscriptionsStore } from './subscriptions.store';
import { isVisibleIn } from './visibility';
import { VisibilitySwitchesStore } from './visibility-switches.store';

const NOT_DRAWN_FROM_FEEDS = () => null;

/** Which feeds a list is drawn from. */
@Injectable({ providedIn: 'root' })
export class SelectionFeeds {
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

  /** Null for a list not drawn from feeds; empty while the feeds are still loading. */
  find(selection: Selection): readonly SubscriptionDto[] | null {
    return bySelectionKind(this.feedsByKind, selection);
  }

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
