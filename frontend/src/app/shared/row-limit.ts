import { Signal, computed, signal } from '@angular/core';

const ROW_LIMIT = 6;

/** A list cut to its first rows behind a "Show more" link (#2663). */
export interface CappedRows<Row> {
  readonly visible: Signal<readonly Row[]>;
  readonly hiddenCount: Signal<number>;
  readonly expanded: Signal<boolean>;
  toggle(): void;
  collapse(): void;
}

export interface CappedRowsSource<Row> {
  rows: () => readonly Row[];
  /** A pinned row past the cap still shows, so the current selection is always visible (#876). */
  isPinned: (row: Row) => boolean;
  /** Lifts the cap without opening "Show more", e.g. while organising or filtering. */
  showAll?: () => boolean;
}

export function cappedRows<Row>(source: CappedRowsSource<Row>): CappedRows<Row> {
  const expanded = signal(false);
  const visible = computed(() => {
    const rows = source.rows();
    if (expanded() || source.showAll?.()) return rows;
    return [...rows.slice(0, ROW_LIMIT), ...rows.slice(ROW_LIMIT).filter(source.isPinned)];
  });
  return {
    visible,
    hiddenCount: computed(() => source.rows().length - visible().length),
    expanded: expanded.asReadonly(),
    toggle: () => expanded.update((open) => !open),
    collapse: () => expanded.set(false),
  };
}
