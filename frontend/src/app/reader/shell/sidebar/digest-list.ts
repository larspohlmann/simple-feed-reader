import { Signal, computed, inject, signal } from '@angular/core';
import { CappedRows, cappedRows } from '../../../shared/row-limit';
import { OrganiseFolder, OrganiseFolders } from './organise-folders.service';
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
  const organiseFolders = inject(OrganiseFolders);
  const openInDrawer = signal(false);
  const unreadFirst = computed(() => unreadFirstRows(rows()));
  const capped = cappedRows({
    rows: unreadFirst,
    isPinned: (row) => row.id === activeId(),
    showAll: organising,
  });
  return {
    open: computed(() => (organising() ? organiseFolders.isOpen(folder) : openInDrawer())),
    capped,
    toggle: () => {
      if (organising()) {
        organiseFolders.toggle(folder);
        return;
      }
      openInDrawer.update((open) => !open);
      capped.collapse();
    },
    isIncluded: (row) => (rows().find(({ id }) => id === row.id) ?? row).includeInDigest,
  };
}
