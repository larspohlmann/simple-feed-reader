import { MarkReadTarget } from '../query/mark-read-target';
import { SubscriptionDto } from '../models';
import { YourStreamTallyDto } from '../sidebar-totals';
import { isSearchFeed, networkOf } from './social-sections';
import { UnreadTotals } from './unread-totals';

/** The rows a marked list's badge sums, or null where a server total is its badge. */
export function rowsCountedBy(target: MarkReadTarget): ((row: SubscriptionDto) => boolean) | null {
  if (target.scope === 'feed') return (row) => row.id === target.id;
  if (target.scope === 'network' && target.feedKind === 'search') {
    return (row) => isSearchFeed(row) && networkOf(row) === target.network;
  }
  return null;
}

/** Each scope's totals with its list read; null where the sidebar counts no badge for the list. */
type TotalsWithListRead = {
  readonly [Scope in MarkReadTarget['scope']]:
    ((totals: UnreadTotals, target: MarkReadTarget & { scope: Scope }) => UnreadTotals) | null;
};

type ZeroTotals = (totals: UnreadTotals, target: MarkReadTarget) => UnreadTotals;

const unchanged = (totals: UnreadTotals): UnreadTotals => totals;

const TOTALS_WITH_LIST_READ: TotalsWithListRead = {
  all: (totals) => ({ ...totals, allItems: 0 }),
  'for-you': (totals) => ({ ...totals, forYou: 0 }),
  tag: (totals, target) => ({ ...totals, tags: withZero(totals.tags, target.id) }),
  group: (totals, target) => ({ ...totals, groups: { ...totals.groups, [target.group]: 0 } }),
  network: networkTotalsWithRead,
  feed: unchanged,
  'your-stream': unchanged,
  search: null,
  'saved-searches': null,
  'saved-search': null,
  'trending-story': null,
};

export function hasSidebarBadge(target: MarkReadTarget): boolean {
  return TOTALS_WITH_LIST_READ[target.scope] !== null;
}

export function unreadTotalsWithListRead(
  totals: UnreadTotals,
  target: MarkReadTarget,
): UnreadTotals {
  const withRead = TOTALS_WITH_LIST_READ[target.scope] as ZeroTotals | null;
  return withRead ? withRead(totals, target) : totals;
}

function networkTotalsWithRead(
  totals: UnreadTotals,
  target: Extract<MarkReadTarget, { scope: 'network' }>,
): UnreadTotals {
  if (target.feedKind === 'search') return totals;
  if (target.feedKind === 'profile') {
    return { ...totals, networkProfiles: withZero(totals.networkProfiles, target.network) };
  }
  return { ...totals, networks: withZero(totals.networks, target.network) };
}

export function yourStreamWithListRead(
  tally: YourStreamTallyDto,
  target: MarkReadTarget,
): YourStreamTallyDto {
  return target.scope === 'your-stream' ? { ...tally, unreadCount: 0 } : tally;
}

function withZero<Key>(counts: ReadonlyMap<Key, number>, key: Key): ReadonlyMap<Key, number> {
  return new Map(counts).set(key, 0);
}
