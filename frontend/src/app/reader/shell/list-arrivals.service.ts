import { Injectable, computed, inject } from '@angular/core';
import { NetworkFeedKind, SocialNetworkName } from '../../core/social-network';
import { SubscriptionDto } from '../models';
import { Selection } from '../query/query';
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

/** Tells when posts arrive in the open list, from the counts the sidebar already polls (#3297). */
@Injectable()
export class ListArrivals {
  private readonly selection = inject(ListContext).selection;
  private readonly heading = inject(ListHeading);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly switches = inject(VisibilitySwitchesStore).switches;

  /**
   * A number that moves with every arrival, 0 until the counts have loaded: the newest post of the list's feeds, since
   * the count of a feed at its cap stands still, or the total of a list no feeds make up.
   */
  readonly mark = computed(() => {
    const feeds = this.feedsOf(this.selection());
    return feeds === null ? this.heading.entryTotal() : findNewestEntryId(feeds);
  });

  /** Null for a list that is not drawn from whole feeds. */
  private feedsOf(selection: Selection): readonly SubscriptionDto[] | null {
    const subscriptions = this.subscriptions.subscriptions();
    switch (selection.kind) {
      case 'all':
        return subscriptions.filter((feed) => isVisibleIn(feed, 'allItems', this.switches()));
      case 'subscription':
        return subscriptions.filter((feed) => feed.id === selection.id);
      case 'tag': {
        const node = this.subscriptions.tagNodeById().get(selection.id);
        return node ? distinctFeedsOf(node) : [];
      }
      case 'group':
        return selection.group === 'tags'
          ? taggedSubscriptions(subscriptions)
          : this.subscriptions.untagged();
      case 'network':
        return selection.feedKind
          ? this.feedsOfKind(selection.network, selection.feedKind)
          : subscriptions.filter((feed) => networkOf(feed) === selection.network);
      default:
        return null;
    }
  }

  private feedsOfKind(
    network: SocialNetworkName,
    kind: NetworkFeedKind,
  ): readonly SubscriptionDto[] {
    const section = this.subscriptions.socialSections().find((each) => each.network === network);
    return section?.groups[kind].subscriptions ?? [];
  }
}
