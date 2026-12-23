import { SOCIAL_NETWORK_NAMES } from '../../core/social-network';
import { SubscriptionDto } from '../../reader/models';
import { isSavedFeed, isSocialFeed, networkOf } from '../../reader/state/social-sections';
import { ChecklistOption } from '../../shared/checklist/checklist';
import { clippedAtWord } from '../../shared/clipped-at-word';
import { hostLabelOf } from '../../shared/url-host';
import { MutedTermKind } from './muted-term';

export interface MutedTermFeeds {
  readonly allFeeds: boolean;
  readonly subscriptionIds: readonly number[];
}

/** The add or change named a feed the user no longer follows. */
export const UNKNOWN_FEED_PROBLEM = 'muted_term_unknown_feed';

export const ALL_FEEDS: MutedTermFeeds = { allFeeds: true, subscriptionIds: [] };

export interface FeedOption extends ChecklistOption<number> {
  readonly detail: string;
  readonly faviconUrl: string | null;
}

const NAMED_FEEDS = 2;
const SHORT_NAME_MAX = 20;

export function buildNameCollator(lang: string): Intl.Collator {
  return new Intl.Collator(lang, { sensitivity: 'base', numeric: true });
}

export function feedOption(subscription: SubscriptionDto): FeedOption {
  const network = networkOf(subscription);
  return {
    key: subscription.id,
    name: subscription.title,
    detail:
      network !== null
        ? SOCIAL_NETWORK_NAMES[network]
        : hostLabelOf(subscription.siteUrl ?? subscription.feedUrl),
    faviconUrl: subscription.faviconUrl,
  };
}

/** The feeds a term of this kind can be given: nothing but a social feed can match an account. */
export function offeredFeeds(
  subscriptions: readonly SubscriptionDto[],
  kind: MutedTermKind,
  collator: Intl.Collator,
): FeedOption[] {
  return subscriptions
    .filter(
      (subscription) =>
        !isSavedFeed(subscription) && (kind !== 'account' || isSocialFeed(subscription)),
    )
    .map(feedOption)
    .sort((left, right) => collator.compare(left.name, right.name));
}

export function shortFeedName(title: string): string {
  const danglingSeparator = /[\s\p{Pd}:|·,]+…$/u;
  return clippedAtWord(title, SHORT_NAME_MAX).replace(danglingSeparator, '…');
}

/** The first chosen feeds by name, and how many the names leave out. */
export function namedFeeds(
  feeds: MutedTermFeeds,
  sortedByTitle: readonly SubscriptionDto[],
): { names: string[]; more: number } {
  const chosen = new Set(feeds.subscriptionIds);
  const names = sortedByTitle
    .filter((subscription) => chosen.has(subscription.id))
    .map((subscription) => subscription.title)
    .slice(0, NAMED_FEEDS);
  return { names, more: feeds.subscriptionIds.length - names.length };
}

/** Only an empty list says so: a chosen id may merely not be among the held rows yet. */
export function hasNoFeedLeft(feeds: MutedTermFeeds): boolean {
  return !feeds.allFeeds && feeds.subscriptionIds.length === 0;
}

export function hasKnownFeed(feeds: MutedTermFeeds, knownIds: ReadonlySet<number>): boolean {
  return feeds.subscriptionIds.some((id) => knownIds.has(id));
}
