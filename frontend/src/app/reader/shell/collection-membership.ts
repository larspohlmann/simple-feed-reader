import { isCollectionSelection } from '../labels/label-folder';
import { EntryDto } from '../models';
import { Selection } from '../query/query';
import { ListContext } from '../state/list-context';
import { MARKS, isMark } from '../state/marks';

/** Takes the row out of `list`, or brings it back, when its new labels change whether it belongs there. */
export function moveWithLabels(list: ListContext, before: EntryDto, after: EntryDto): void {
  const belonged = belongsInCollection(list.selection(), before);
  const belongs = belongsInCollection(list.selection(), after);
  if (belonged && !belongs) list.markLeaving(after.id);
  if (!belonged && belongs) list.stayInList(after.id);
}

/** Takes the rows the deleted label alone held out of the whole Labels list, while they still carry it. The label's
 *  own list is left alone: the sidebar leads from it to the whole one. */
export function leaveWithDeletedLabel(list: ListContext, labelId: number): void {
  const selection = list.selection();
  if (selection.kind !== 'labeled' || selection.label !== undefined) return;
  list.entries.entries().forEach((entry) => {
    const labels = entry.labels.filter((label) => label.id !== labelId);
    moveWithLabels(list, entry, { ...entry, labels });
  });
}

/** Whether a Favorites, Kept or Labels list holds the entry, by its mark and its labels; true for any other list. */
function belongsInCollection(selection: Selection, entry: EntryDto): boolean {
  if (!isCollectionSelection(selection)) return true;
  if (isMark(selection.kind) && !MARKS[selection.kind](entry)) return false;
  if (selection.label === undefined) return selection.kind !== 'labeled' || entry.labels.length > 0;
  if (selection.label === 'unlabeled') return entry.labels.length === 0;
  return entry.labels.some((label) => label.id === selection.label);
}
