import { FeedGroupName } from '../core/feed-group';
import { SocialNetworkName } from '../core/social-network';

export interface SidebarTotalsDto {
  favoritesCount: number;
  keptCount: number;
  sharedCount: number;
  likedCount: number;
  viewedCount: number;
  unreadTotals: UnreadTotalsDto;
}

export interface SubscriptionCountsDto {
  id: number;
  unreadCount: number;
  entryCount: number;
  newestEntryId: number;
}

/** The sidebar poll's cheap payload (#720): unread and entry counts per feed
 *  plus the totals, without the feeds, tags or descriptions the
 *  full list carries. A feed absent from `subscriptions` has no entries. */
export interface SubscriptionCountsResponse extends SidebarTotalsDto {
  subscriptions: SubscriptionCountsDto[];
}

/** Unread per scope, each article counted once within its scope (#1679). */
export interface UnreadTotalsDto {
  allItems: number;
  tags: { id: number; unreadCount: number }[];
  networks: { network: SocialNetworkName; unreadCount: number; profilesUnreadCount: number }[];
  groups: Record<FeedGroupName, number>;
}
