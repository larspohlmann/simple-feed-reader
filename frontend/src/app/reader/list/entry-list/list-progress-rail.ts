import { effect, inject } from '@angular/core';
import { PageScrollbar } from '../../../shared/page-scrollbar/page-scrollbar';
import { ScrollProgressRail } from '../../../shared/progress-rail/scroll-progress-rail';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { EstimatedListBottom, EstimatedListBottomOptions } from './estimated-list-bottom';

export interface ListProgressRailOptions extends EstimatedListBottomOptions {
  readonly scroller: () => ScrollHost | undefined;
}

/** The rail beside a paged list, standing in for the page's scrollbar. Call it in a field initializer, for its effects. */
export function buildListProgressRail(options: ListProgressRailOptions): ScrollProgressRail {
  const listBottom = new EstimatedListBottom(options);
  const rail = new ScrollProgressRail({
    scroller: options.scroller,
    contentBottom: listBottom.measure,
    layout: listBottom.layout,
  });
  const pageScrollbar = inject(PageScrollbar);
  effect((onCleanup) => {
    if (rail.replacesScrollbar()) onCleanup(pageScrollbar.hide());
  });
  return rail;
}
