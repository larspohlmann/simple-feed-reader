import { Signal, computed, effect } from '@angular/core';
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
  readonly loading: Signal<boolean>;
  readonly arrivedBatches: Signal<readonly ReadonlySet<number>[]>;
}

/** Where a paged list would end with every entry loaded (#1392): the progress rail's
 *  content end for the list. Built in a field initializer, for its effect. */
export class EstimatedListBottom {
  private highestTotal = 0;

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

  private readonly _resetOnLoadEdge = effect(() => {
    this.options.loading();
    this.highestTotal = 0;
  });

  /** A first page put in place of the list lands without a load, but with a fresh, empty set of batches. */
  private readonly _resetOnLanding = effect(() => {
    if (this.options.arrivedBatches().length === 0) this.highestTotal = 0;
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
      totalEntries: layout.loadedTotal ?? this.raiseHeldTotal(layout.headerTotal),
      complete: layout.complete,
    });
  };

  /** Keeps the highest count since the load began: reading lowers an unread count
   *  while the read rows stay on screen. */
  private raiseHeldTotal(headerTotal: number | null): number | null {
    this.highestTotal = Math.max(this.highestTotal, headerTotal ?? 0);
    return this.highestTotal > 0 ? this.highestTotal : null;
  }
}
