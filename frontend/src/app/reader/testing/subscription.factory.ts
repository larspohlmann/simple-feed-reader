import { SocialNetworkName } from '../../core/social-network';
import { SubscriptionDto } from '../models';

/**
 * A healthy, minimally-filled `SubscriptionDto` for specs. Pass `partial` to
 * override only the fields a test cares about.
 */
export function makeSubscription(partial: Partial<SubscriptionDto> = {}): SubscriptionDto {
  return {
    id: 1,
    feedId: 1,
    title: 'Feed',
    faviconUrl: null,
    customTitle: null,
    feedUrl: 'https://feed.example/rss',
    siteUrl: null,
    description: null,
    imageUrl: null,
    status: 'active',
    sourceFormat: 'xml',
    createdAt: '2026-01-01T00:00:00Z',
    lastFetchedAt: null,
    lastSuccessfulFetchAt: null,
    lastNewContentAt: null,
    nextFetchAt: null,
    consecutiveFailures: 0,
    lastErrorMessage: null,
    position: 0,
    tags: [],
    unreadCount: 0,
    entryCount: 0,
    newestEntryId: null,
    includeInAllItems: true,
    includeInForYou: true,
    includeInYourStream: true,
    includeInSavedSearches: true,
    includeInTrending: true,
    language: null,
    languageEditable: true,
    social: null,
    ...partial,
  };
}

/** A "Saved from <network>" feed, shaped as the API sends it. */
export function makeNetworkSavedFeed(
  network: SocialNetworkName,
  partial: Partial<SubscriptionDto> = {},
): SubscriptionDto {
  return makeSubscription({
    sourceFormat: 'saved',
    social: { network, accountId: null, kind: 'saved' },
    ...partial,
  });
}
