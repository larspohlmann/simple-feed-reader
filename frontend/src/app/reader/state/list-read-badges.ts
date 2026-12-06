import { MarkReadTarget } from '../query/mark-read-target';
import { SubscriptionDto } from '../models';
import { YourStreamTallyDto } from '../sidebar-totals';
import { isSearchFeed, networkOf } from './social-sections';
import { UnreadTotals } from './unread-totals';

const SCOPES_WITHOUT_SIDEBAR_BADGE: ReadonlySet<MarkReadTarget['scope']> = new Set([
  'search',
  'saved-searches',
  'saved-search',
  'trending-story',
]);

export function hasSidebarBadge(target: MarkReadTarget): boolean {
  return !SCOPES_WITHOUT_SIDEBAR_BADGE.has(target.scope);
}

/** The rows a marked list's badge sums, or null where a server total is its badge. */
export function rowsCountedBy(target: MarkReadTarget): ((row: SubscriptionDto) => boolean) | null {
  if (target.scope === 'feed') return (row) => row.id === target.id;
  if (target.scope === 'network' && target.feedKind === 'search') {
    return (row) => isSearchFeed(row) && networkOf(row) === target.network;
  }
  return null;
}

type TotalsWithListRead = {
  readonly [Scope in MarkReadTarget['scope']]: (
    totals: UnreadTotals,
    target: MarkReadTarget & { scope: Scope },
  ) => UnreadTotals;
};

const unchanged = (totals: UnreadTotals): UnreadTotals => totals;

const TOTALS_WITH_LIST_READ: TotalsWithListRead = {
  all: (totals) => ({ ...totals, allItems: 0 }),
  'for-you': (totals) => ({ ...totals, forYou: 0 }),
  tag: (totals, target) => ({ ...totals, tags: withZero(totals.tags, target.id) }),
  group: (totals, target) => ({ ...totals, groups: { ...totals.groups, [target.group]: 0 } }),
  network: networkTotalsWithRead,
  feed: unchanged,
  'your-stream': unchanged,
  search: unchanged,
  'saved-searches': unchanged,
  'saved-search': unchanged,
  'trending-story': unchanged,
};

export function unreadTotalsWithListRead(
  totals: UnreadTotals,
  target: MarkReadTarget,
): UnreadTotals {
  const withRead = TOTALS_WITH_LIST_READ[target.scope] as (
    totals: UnreadTotals,
    target: MarkReadTarget,
  ) => UnreadTotals;
  return withRead(totals, target);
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
