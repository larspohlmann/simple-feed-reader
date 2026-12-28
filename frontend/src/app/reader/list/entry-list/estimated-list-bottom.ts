import { Signal, computed, linkedSignal } from '@angular/core';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { ListItem } from '../../state/list-item';
import { TitleCount } from '../list-header/list-header.component';
import { ListContent } from './list-content';
import { estimatedListBottom } from './list-length';

export interface EstimatedListBottomOptions {
  readonly content: ListContent;
  readonly items: Signal<ListItem[]>;
  readonly hasMore: Signal<boolean>;
  readonly titleCount: Signal<TitleCount>;
  readonly isSearch: Signal<boolean>;
  readonly landings: Signal<number>;
}

interface LandedTotal {
  readonly landings: number;
  readonly total: number | null;
}

/** Where a paged list would end with every entry loaded (#1392): the progress rail's
 *  content end for the list. */
export class EstimatedListBottom {
  /** The header's count, unless a search (which has none) or nothing is counted yet. */
  private readonly headerTotal = computed(() => {
    const count = this.options.titleCount().value;
    return this.options.isSearch() || count === 0 ? null : count;
  });

  /** Everything but the row geometry that moves the list's end. */
  readonly layout = computed(() => ({
    shownEntries: this.options.content.renderedVisibleCount(),
    renderedEntries: this.options.content.rendered().length,
    complete: this.options.content.complete(),
    headerTotal: this.headerTotal(),
    loadedTotal: this.options.hasMore() ? null : this.options.items().length,
  }));

  /** The highest count since the first page landed: reading lowers an unread count
   *  while the read rows stay on screen. */
  private readonly heldTotal = linkedSignal<LandedTotal, number | null>({
    source: () => ({ landings: this.options.landings(), total: this.headerTotal() }),
    computation: ({ landings, total }, previous) =>
      previous?.source.landings === landings
        ? Math.max(previous.value ?? 0, total ?? 0) || null
        : total,
  });

  constructor(private readonly options: EstimatedListBottomOptions) {}

  readonly measure = (scroller: ScrollHost): number | null => {
    const slots = scroller.content.querySelectorAll<HTMLElement>('.row-slot');
    if (slots.length === 0) return null;
    const layout = this.layout();
    return estimatedListBottom({
      rowsTop: scroller.toContentY(slots[0].getBoundingClientRect().top),
      rowsBottom: scroller.toContentY(slots[slots.length - 1].getBoundingClientRect().bottom),
      shownEntries: layout.shownEntries,
      renderedEntries: layout.renderedEntries,
      totalEntries: layout.loadedTotal ?? this.heldTotal(),
      complete: layout.complete,
    });
  };
}
