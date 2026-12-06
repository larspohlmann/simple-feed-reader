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

export function unreadTotalsWithListRead(
  totals: UnreadTotals,
  target: MarkReadTarget,
): UnreadTotals {
  switch (target.scope) {
    case 'all':
      return { ...totals, allItems: 0 };
    case 'for-you':
      return { ...totals, forYou: 0 };
    case 'tag':
      return { ...totals, tags: withZero(totals.tags, target.id) };
    case 'group':
      return { ...totals, groups: { ...totals.groups, [target.group]: 0 } };
    case 'network':
      if (target.feedKind === 'search') return totals;
      if (target.feedKind === 'profile') {
        return { ...totals, networkProfiles: withZero(totals.networkProfiles, target.network) };
      }
      return { ...totals, networks: withZero(totals.networks, target.network) };
    default:
      return totals;
  }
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
