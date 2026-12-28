import { NetworkFeedKind, SOCIAL_NETWORKS, SocialNetworkName } from '../../core/social-network';
import { SubscriptionDto } from '../../reader/models';
import {
  NETWORK_FEED_KINDS_IN_ORDER,
  SocialSection,
  buildSocialSections,
  isSavedFeed,
  networkOf,
} from '../../reader/state/social-sections';
import { NO_UNREAD_TOTALS } from '../../reader/state/unread-totals';

export type NetworkGroupKey = SocialNetworkName | `${SocialNetworkName}/${NetworkFeedKind}`;

/** A network, or one kind of its feeds. */
export interface OrganiseNetwork {
  readonly name: SocialNetworkName;
  readonly feedKind: NetworkFeedKind | null;
}

export interface NetworkFeeds {
  readonly key: NetworkGroupKey;
  readonly parentKey: SocialNetworkName | null;
  readonly network: OrganiseNetwork;
  /** The feeds listed right under the head. */
  readonly subscriptions: SubscriptionDto[];
  /** Those and the feeds of its subgroups. */
  readonly members: SubscriptionDto[];
}

/** Each network that holds a feed, followed by its feed kinds that hold one. */
export function networkFeeds(subscriptions: readonly SubscriptionDto[]): NetworkFeeds[] {
  const sections = buildSocialSections(subscriptions, [], NO_UNREAD_TOTALS);

  return SOCIAL_NETWORKS.flatMap((network) =>
    buildNetworkEntries(
      network,
      sections.find((section) => section.network === network),
      // The section's own `saved` leaves an empty one out; this page lists it.
      subscriptions.filter(
        (subscription) => networkOf(subscription) === network && isSavedFeed(subscription),
      ),
    ),
  );
}

function buildNetworkEntries(
  network: SocialNetworkName,
  section: SocialSection | undefined,
  savedFeeds: readonly SubscriptionDto[],
): NetworkFeeds[] {
  const direct = [
    ...(section?.accounts.flatMap((account) => account.subscriptions) ?? []),
    ...savedFeeds,
  ];
  const kinds = NETWORK_FEED_KINDS_IN_ORDER.map((feedKind) =>
    buildFeedKindEntry(network, feedKind, [...(section?.groups[feedKind].subscriptions ?? [])]),
  ).filter((entry) => entry.members.length > 0);
  const members = [...direct, ...kinds.flatMap((entry) => entry.members)];
  if (members.length === 0) return [];
  const head: NetworkFeeds = {
    key: network,
    parentKey: null,
    network: { name: network, feedKind: null },
    subscriptions: direct,
    members,
  };

  return [head, ...kinds];
}

function buildFeedKindEntry(
  network: SocialNetworkName,
  feedKind: NetworkFeedKind,
  subscriptions: SubscriptionDto[],
): NetworkFeeds {
  return {
    key: `${network}/${feedKind}`,
    parentKey: network,
    network: { name: network, feedKind },
    subscriptions,
    members: subscriptions,
  };
}
