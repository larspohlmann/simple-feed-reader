import { Signal, computed, linkedSignal, untracked } from '@angular/core';
import { sameMembers } from '../../state/same-members';

interface UnreadRow {
  readonly id: number;
  readonly unreadCount: number;
}

/** Rows ranked by unread count, a tie in the source's order. The order holds while only counts change, so
 *  reading an entry does not move the rows under the reader (#876). */
export interface UnreadFirstRows<Row> {
  readonly ordered: Signal<readonly Row[]>;
  /** For a section that opens: ranks by the current counts. */
  rankAgain(): void;
}

export function unreadFirstRows<Row extends UnreadRow>(
  rows: () => readonly Row[],
): UnreadFirstRows<Row> {
  const rankedIds = linkedSignal<readonly Row[], readonly number[]>({
    source: rows,
    computation: (current, previous) =>
      previous && hasSameIds(current, previous.value) ? previous.value : rankIds(current),
  });
  return {
    ordered: computed(() => {
      const ids = rankedIds();
      return [...rows()].sort((left, right) => ids.indexOf(left.id) - ids.indexOf(right.id));
    }),
    rankAgain: () => rankedIds.set(rankIds(untracked(rows))),
  };
}

function rankIds(rows: readonly UnreadRow[]): number[] {
  return [...rows].sort((left, right) => right.unreadCount - left.unreadCount).map((row) => row.id);
}

function hasSameIds(rows: readonly UnreadRow[], ids: readonly number[]): boolean {
  return sameMembers(new Set(rows.map((row) => row.id)), new Set(ids));
}
