import { Injectable, inject } from '@angular/core';
import { EntryDto } from '../models';
import { EntryRowCache } from '../state/entry-row-cache';
import { EntryStatesLoader } from '../state/entry-states-loader';
import { LabelChange } from '../state/in-flight-label-changes';
import { ListContext } from '../state/list-context';
import { moveWithLabels } from './collection-membership';

/** The other copies of an article a label was taken off (#3219): a label a rule set is off them too, and only the
 *  server knows which it set there. */
@Injectable({ providedIn: 'root' })
export class LabelledCopies {
  private readonly rows = inject(EntryRowCache);
  private readonly states = inject(EntryStatesLoader);

  /** Asks again about the copies on screen that show the label, and lets those that lost it leave `list`. */
  refreshAfterDetach(list: ListContext, { entryId, label }: LabelChange): void {
    const copies = this.findCopies(list, entryId).filter((copy) =>
      copy.labels.some(({ id }) => id === label.id),
    );
    this.states.refresh(
      copies.map((copy) => copy.id),
      () => copies.forEach((copy) => moveWithLabels(list, copy, this.rows.entry(copy.id) ?? copy)),
    );
  }

  /** Those folded into the entry's own row, and those of its post in any other list. */
  private findCopies(list: ListContext, entryId: number): EntryDto[] {
    const ids = new Set([
      ...collectFoldedIds(list, entryId),
      ...this.rows.collectIdsWithCopies(entryId),
    ]);
    ids.delete(entryId);
    return [...ids].flatMap((id) => this.rows.entry(id) ?? []);
  }
}

/** The entry and the copies `list` folds into one row with it; none when it lists no such row. */
function collectFoldedIds(list: ListContext, entryId: number): number[] {
  const foldedIds = list.entries
    .entries()
    .map((row) => [row.id, ...(row.duplicates ?? []).map((copy) => copy.id)]);
  return foldedIds.find((ids) => ids.includes(entryId)) ?? [];
}
