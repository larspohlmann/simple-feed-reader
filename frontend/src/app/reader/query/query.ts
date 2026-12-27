import { ListOrder } from '../models';
import { LabelCollection, LabelFilter } from '../labels/labels.models';
import { TrendingWindow } from '../trending/trending.models';
import { FeedGroupName } from '../../core/feed-group';
import { phraseWithin } from './search-term';
import { NetworkFeedKind, SocialNetworkName } from '../../core/social-network';

/** A list that takes the newest/oldest order. */
interface OrderedList {
  /** Absent means newest first. */
  order?: ListOrder;
}

/** A saved collection, whole or narrowed to one label or to the posts without any (#2581). */
type LabelledList = OrderedList & { label?: LabelFilter };

/** A list that takes the unread switch and the newest/oldest order. */
type FilteredList = OrderedList & { unread: boolean };

/** What each kind of list carries beside its kind. */
interface SelectionFields {
  all: FilteredList;
  tag: FilteredList & { id: number };
  subscription: FilteredList & { id: number };
  network: FilteredList & { network: SocialNetworkName; feedKind?: NetworkFeedKind };
  group: FilteredList & { group: FeedGroupName };
  favorites: LabelledList;
  kept: LabelledList;
  labeled: FilteredList & { label?: number };
  shared: OrderedList;
  liked: OrderedList;
  viewed: OrderedList;
  'for-you': Pick<FilteredList, 'unread'>;
  'your-stream': FilteredList;
  trending: { window: TrendingWindow };
  notifications: { network: SocialNetworkName };
  'saved-searches': FilteredList;
  'saved-search': FilteredList & { id: number };
  'trending-story': FilteredList & { id: number };
  search: FilteredList & { term: string };
}

export type SelectionKind = keyof SelectionFields;
export type SelectionOf<K extends SelectionKind> = {
  [Kind in K]: { kind: Kind } & SelectionFields[Kind];
}[K];
export type Selection = SelectionOf<SelectionKind>;
export type FilteredSelection = Extract<Selection, { unread: boolean }>;
type OrderedSelection = Exclude<Selection, { kind: 'for-you' | 'trending' | 'notifications' }>;

/** A Trending story's list as it opens, before the reader's switches apply (#2329). */
export function trendingStorySelection(id: number): SelectionOf<'trending-story'> {
  return { kind: 'trending-story', id, unread: false };
}

/** A collection's list, narrowed to `label` unless it is null. The labelled articles have no posts without a label,
 *  so 'unlabeled' leaves them whole. */
export function labelledSelection(kind: LabelCollection, label: LabelFilter | null): Selection {
  if (kind !== 'labeled') return label === null ? { kind } : { kind, label };
  return typeof label === 'number' ? { kind, unread: false, label } : { kind, unread: false };
}

/** One arm per kind, each handed the selection already narrowed to that kind. */
export type BySelectionKind<R> = { [K in SelectionKind]: (selection: SelectionOf<K>) => R };

export function bySelectionKind<R>(table: BySelectionKind<R>, selection: Selection): R {
  return armFor(table, selection.kind)(selection);
}

// The selection's own kind picked the arm, so it fits; TypeScript cannot correlate the two (TS #30581).
function armFor<K extends SelectionKind, R>(
  table: BySelectionKind<R>,
  kind: K,
): (selection: SelectionOf<K>) => R {
  return table[kind];
}

/** Which feeds a refresh covers: all the user's due feeds, one feed, a tag's
 *  feeds, a network's feeds, a sidebar section's feeds, or the never-fetched ones. */
export type RefreshScope =
  | { kind: 'all' }
  | { kind: 'feed'; feedId: number }
  | { kind: 'tag'; tagId: number }
  | { kind: 'network'; network: SocialNetworkName; feedKind?: NetworkFeedKind }
  | { kind: 'group'; group: FeedGroupName }
  | { kind: 'neverFetched' };

/** Whether two selections name the same list. Selections are rebuilt from the
 *  route on every navigation, so they are never reference-equal. */
export function sameSelection(left: Selection, right: Selection): boolean {
  return (
    left.kind === right.kind &&
    identityKey(left) === identityKey(right) &&
    isUnreadOnly(left) === isUnreadOnly(right) &&
    listOrderOf(left) === listOrderOf(right)
  );
}

/** What tells two lists of one kind apart: the id, term, network, group or window the kind carries. */
export function identityKey(selection: Selection): string {
  return bySelectionKind(IDENTITY_KEY, selection);
}

/** Names a list whatever its order and unread switch. */
export function listKey(selection: Selection): string {
  return `${selection.kind}:${identityKey(selection)}`;
}

const IDENTITY_KEY: BySelectionKind<string> = {
  all: () => '',
  tag: (selection) => String(selection.id),
  subscription: (selection) => String(selection.id),
  network: (selection) =>
    selection.feedKind ? `${selection.network}:${selection.feedKind}` : selection.network,
  group: (selection) => selection.group,
  favorites: (selection) => String(selection.label ?? ''),
  kept: (selection) => String(selection.label ?? ''),
  labeled: (selection) => String(selection.label ?? ''),
  shared: () => '',
  liked: () => '',
  viewed: () => '',
  'for-you': () => '',
  'your-stream': () => '',
  trending: (selection) => selection.window,
  notifications: (selection) => selection.network,
  'saved-searches': () => '',
  'saved-search': (selection) => String(selection.id),
  'trending-story': (selection) => String(selection.id),
  search: (selection) => selection.term,
};

/** `Selection.term` with the trailing whole-word-match space stripped for
 *  display. The space must reach the server (`EntryQuery.q`) and stay in
 *  `Selection.term` (part of identity, see `sameSelection`) — this is only
 *  for human-readable strings like the list title. */
export function visibleSearchTerm(term: string): string {
  // A phrase shows as its bare inner text — the wrapping quotes are the mode
  // signal, surfaced by the "Phrase" pill instead, exactly as the trailing
  // whole-word space is dropped here and shown as its own pill (#702).
  return phraseWithin(term) ?? term.trimEnd();
}

/** Whether the list offers the "All posts / only unread" switch. Favorites,
 *  kept, shared, liked, viewed and Trending carry no unread flag: they do not. */
export function hasUnreadFilter(selection: Selection): selection is FilteredSelection {
  return 'unread' in selection;
}

export function withUnreadPreference(selection: Selection, unreadOnly: boolean): Selection {
  return hasUnreadFilter(selection) ? { ...selection, unread: unreadOnly } : selection;
}

/** Whether the list shows only unread posts; never true for a list without the switch. */
export function isUnreadOnly(selection: Selection): boolean {
  return hasUnreadFilter(selection) && selection.unread;
}

/** The search on screen, trailing whole-word space included; empty outside a search. */
export function searchTermOf(selection: Selection): string {
  return selection.kind === 'search' ? selection.term : '';
}

/** The window Trending shows, or null on every other list. */
export function trendingWindowOf(selection: Selection): TrendingWindow | null {
  return selection.kind === 'trending' ? selection.window : null;
}

export function notificationsNetworkOf(selection: Selection): SocialNetworkName | null {
  return selection.kind === 'notifications' ? selection.network : null;
}

export function selectedTagIdOf(selection: Selection): number | null {
  return selection.kind === 'tag' ? selection.id : null;
}

export function selectedGroupOf(selection: Selection): FeedGroupName | null {
  return selection.kind === 'group' ? selection.group : null;
}

/** The saved search on screen, or null on every other list, the combined view included. */
export function selectedSavedSearchIdOf(selection: Selection): number | null {
  return selection.kind === 'saved-search' ? selection.id : null;
}

/** Whether the list offers the newest/oldest-first toggle; the ranked for-you
 *  and Trending lists have no date order to reverse. */
export function hasListOrder(selection: Selection): selection is OrderedSelection {
  return (
    selection.kind !== 'for-you' &&
    selection.kind !== 'trending' &&
    selection.kind !== 'notifications'
  );
}

export function listOrderOf(selection: Selection): ListOrder {
  return hasListOrder(selection) ? (selection.order ?? 'newest') : 'newest';
}

/** Applies an order to a selection parsed from the URL, which never carries one. */
export function withListOrder(selection: Selection, order: ListOrder): Selection {
  return hasListOrder(selection) && order === 'oldest' ? { ...selection, order } : selection;
}

/** Trending is a picture of the news, not an inbox: nothing in it is marked read in bulk (#2017). */
export function offersMarkAboveRead(selection: Selection): boolean {
  return selection.kind !== 'trending' && selection.kind !== 'notifications';
}

/** Where a list's order is remembered: per feed, tag, saved search and view, and
 *  once for every direct search, whose terms are throwaway. */
export function listOrderKey(selection: Selection): string | null {
  if (!hasListOrder(selection)) return null;
  if (selection.kind === 'search') return 'search';
  const identity = identityKey(selection);
  return identity === '' ? selection.kind : `${selection.kind}:${identity}`;
}

/** The lists drawn from feeds: all of them, a tag's, one feed's, a network's or a sidebar group's. Each kind decides. */
const FEED_LIST: Record<SelectionKind, boolean> = {
  all: true,
  tag: true,
  subscription: true,
  network: true,
  group: true,
  favorites: false,
  kept: false,
  labeled: false,
  shared: false,
  liked: false,
  viewed: false,
  'for-you': false,
  'your-stream': false,
  trending: false,
  notifications: false,
  'saved-searches': false,
  'saved-search': false,
  'trending-story': false,
  search: false,
};

export function isFeedList(selection: Selection): boolean {
  return FEED_LIST[selection.kind];
}

const COUNT_TRACKS_LIST: Record<SelectionKind, boolean> = {
  all: true,
  tag: true,
  subscription: true,
  network: true,
  group: true,
  favorites: true,
  kept: true,
  labeled: true,
  shared: true,
  liked: true,
  viewed: true,
  'for-you': true,
  'your-stream': true,
  trending: false,
  notifications: false,
  'saved-searches': true,
  'saved-search': true,
  'trending-story': false,
  search: false,
};

export function countTracksList(selection: Selection): boolean {
  return COUNT_TRACKS_LIST[selection.kind];
}

const OFFERS_NEW_POSTS: Record<SelectionKind, boolean> = {
  all: true,
  tag: true,
  subscription: true,
  network: true,
  group: true,
  favorites: true,
  kept: true,
  labeled: true,
  shared: true,
  liked: true,
  viewed: true,
  'for-you': false,
  'your-stream': true,
  trending: false,
  notifications: false,
  'saved-searches': true,
  'saved-search': true,
  'trending-story': false,
  search: false,
};

/** Whether a list offers the posts that arrived while it was open (#3295): time-ordered, newest first. */
export function watchesNewPosts(selection: Selection): boolean {
  return OFFERS_NEW_POSTS[selection.kind] && listOrderOf(selection) === 'newest';
}

/** Whether the list header offers a refresh: the feed lists refresh their feeds, notifications reload themselves. */
export function offersRefresh(selection: Selection): boolean {
  return isFeedList(selection) || selection.kind === 'notifications';
}

/** A view that shows one logical stream, not an aggregation of feeds: a single
 *  subscription, or a ranked list (for you, Trending). Carries a "last refreshed" label and
 *  never collapses same-source runs into a group widget (would hide/reorder entries). */
export function isSingleStreamView(selection: Selection): boolean {
  return (
    selection.kind === 'subscription' ||
    selection.kind === 'for-you' ||
    selection.kind === 'trending'
  );
}
