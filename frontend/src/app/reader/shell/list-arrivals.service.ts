import { Injectable, computed, inject } from '@angular/core';
import { ListContext } from '../state/list-context';
import { SelectionFeeds } from '../state/selection-feeds';
import { findNewestEntryId } from '../state/subscription-derivations';
import { ListHeading } from './list-heading.service';

/** Tells when posts arrive in the open list, from the counts the sidebar already polls (#3297). */
@Injectable()
export class ListArrivals {
  private readonly selection = inject(ListContext).selection;
  private readonly heading = inject(ListHeading);
  private readonly selectionFeeds = inject(SelectionFeeds);

  /** 0 until the counts have loaded. For feeds the newest post id, as a feed's count stands still at its cap. */
  readonly mark = computed(() => {
    const feeds = this.selectionFeeds.find(this.selection());
    return feeds === null ? this.heading.entryTotal() : findNewestEntryId(feeds);
  });
}
