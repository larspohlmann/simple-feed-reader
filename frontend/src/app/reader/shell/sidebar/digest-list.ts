import { Signal, computed, signal } from '@angular/core';
import { CappedRows, cappedRows } from '../../../shared/row-limit';
import { OrganiseFolder, organisableToggle } from './organise-folders.service';
import { unreadFirstRows } from './unread-first-rows';

interface DigestListRow {
  readonly id: number;
  readonly unreadCount: number;
  readonly includeInDigest: boolean;
}

interface DigestListSource<Row> {
  folder: OrganiseFolder;
  rows: Signal<readonly Row[]>;
  activeId: Signal<number | null>;
  organising: Signal<boolean>;
}

/** The sidebar folder of saved searches or of followed stories. */
export interface DigestList<Row> {
  readonly open: Signal<boolean>;
  readonly capped: CappedRows<Row>;
  toggle(): void;
  /** Reads the current rows, as `row` may predate a change. */
  isIncluded(row: Row): boolean;
}

export function digestList<Row extends DigestListRow>(
  source: DigestListSource<Row>,
): DigestList<Row> {
  const { folder, rows, activeId, organising } = source;
  const openInDrawer = signal(false);
  const unreadFirst = computed(() => unreadFirstRows(rows()));
  const capped = cappedRows({
    rows: unreadFirst,
    isPinned: (row) => row.id === activeId(),
    showAll: organising,
  });
  const { expanded, toggle } = organisableToggle({
    folder: () => folder,
    organising,
    drawer: {
      expanded: openInDrawer,
      toggle: () => {
        openInDrawer.update((open) => !open);
        capped.collapse();
      },
    },
  });
  return {
    open: expanded,
    capped,
    toggle,
    isIncluded: (row) => (rows().find(({ id }) => id === row.id) ?? row).includeInDigest,
  };
}
