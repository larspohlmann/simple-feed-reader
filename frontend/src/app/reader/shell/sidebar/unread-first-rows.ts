import { Signal, computed, linkedSignal, untracked } from '@angular/core';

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
      const byId = new Map(rows().map((row) => [row.id, row]));
      return rankedIds()
        .map((id) => byId.get(id))
        .filter((row): row is Row => row !== undefined);
    }),
    rankAgain: () => rankedIds.set(rankIds(untracked(rows))),
  };
}

function rankIds(rows: readonly UnreadRow[]): number[] {
  return [...rows].sort((left, right) => right.unreadCount - left.unreadCount).map((row) => row.id);
}

function hasSameIds(rows: readonly UnreadRow[], ids: readonly number[]): boolean {
  const known = new Set(ids);
  return rows.length === ids.length && rows.every((row) => known.has(row.id));
}
