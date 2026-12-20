import { TitleCount } from '../list/list-header/list-header.component';
import { FilteredSelection } from '../query/query';

export function unread(value: number): TitleCount {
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
