import type { FilteredSelection } from '../../query/query';
import type { TitleCount } from './list-header.component';

function unread(value: number): TitleCount {
  return { value, counts: 'unread' };
}

export function items(value: number): TitleCount {
  return { value, counts: 'items' };
}

/** The unread count under "Only unread", every post under "All posts". */
export function bySwitch(
  selection: FilteredSelection,
  unreadCount: number,
  allCount: number,
): TitleCount {
  return selection.unread ? unread(unreadCount) : items(allCount);
}
