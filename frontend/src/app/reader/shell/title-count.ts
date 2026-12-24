import { TitleCount } from '../list/list-header/list-header.component';
import { LabelsStore } from '../labels/labels.store';
import { FilteredSelection, SelectionOf } from '../query/query';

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

/** One label's articles, or every labelled one, also for a label that no longer exists. */
export function labelledArticles(
  selection: SelectionOf<'labeled'>,
  labels: LabelsStore,
): TitleCount {
  const label = labels.labels().find((tally) => tally.id === selection.label);
  return bySwitch(
    selection,
    label?.unreadCount ?? labels.unreadLabeledCount(),
    label?.articleCount ?? labels.labeledCount(),
  );
}
