import { DOCUMENT } from '@angular/common';
import { DestroyRef, Injectable, inject } from '@angular/core';
import { ScrollHosts } from '../../shared/scroll-host/scroll-hosts.service';
import type { PageLayer } from '../../shared/scroll-host/page-layer';
import { PageOffsetHold } from './page-offset-hold';
import { LayoutService } from '../layout.service';

/** On `<html>` while a layer over the list owns the page; its rail stands in for the scrollbar. */
export const PAGE_OVERLAID_CLASS = 'page-overlaid';
/** On touch, a layer over another opens this far down: offset 0 shows Safari's bar, and a drag
 *  ending within a toolbar's height of the top shows Brave's (#2088). */
export const PAGE_LEAD_REM = 6;

/** One page, stacked layers (#2038): the top one is in the flow and owns the document's offset,
 *  every one beneath is pinned at its own. The one place a layer switch writes the page offset. */
@Injectable()
export class PageScrollOwner {
  private readonly document = inject(DOCUMENT);
  private readonly page = inject(ScrollHosts).forPage(this.document.body);
  private readonly offsetHold = new PageOffsetHold(this.page);
  private readonly layout = inject(LayoutService);
  private readonly layers: PageLayer[] = [];

  constructor() {
    inject(DestroyRef).onDestroy(() =>
      this.document.documentElement.classList.remove(PAGE_OVERLAID_CLASS),
    );
  }

  enter(layer: PageLayer): void {
    this.offsetHold.release();
    const beneath = this.layers.at(-1);
    this.layers.push(layer);
    this.markOverlaid();
    if (!beneath) return;
    layer.leadBy(this.layout.isCoarse() ? PAGE_LEAD_REM * this.remPx() : 0);
    const from = this.page.scrollTop;
    beneath.pinAt(from);
    this.offsetHold.handOff({ from, to: layer.lead });
  }

  /** Pins the leaver so its leave animation plays in place, and gives the page back to the
   *  layer beneath at its offset, all before the next paint. */
  leave(layer: PageLayer): void {
    const index = this.layers.indexOf(layer);
    if (index === -1) return;
    const onTop = index === this.layers.length - 1;
    this.layers.splice(index, 1);
    this.markOverlaid();
    if (!onTop) return;
    this.offsetHold.release();
    const from = this.page.scrollTop;
    layer.pinAt(from);
    const beneath = this.layers.at(-1);
    if (beneath) this.giveBackTo(beneath, from);
  }

  /** The layer stays pinned until the offset holds: iOS WebKit blanks one that joins the flow in the
   *  frame the page is scrolled (#2969). Pinned it has no height, so its container reserves it. */
  private giveBackTo(layer: PageLayer, from: number): void {
    const container = layer.element.parentElement;
    const to = layer.pinnedTop;
    layer.uncover();
    container?.style.setProperty('min-height', `${layer.element.offsetHeight}px`);
    this.offsetHold.handOff({ from, to }, () => {
      const top = layer.unpin();
      container?.style.removeProperty('min-height');
      if (top !== to) this.page.scrollTop = top;
    });
  }

  private remPx(): number {
    return parseFloat(getComputedStyle(this.document.documentElement).fontSize) || 16;
  }

  private markOverlaid(): void {
    this.document.documentElement.classList.toggle(PAGE_OVERLAID_CLASS, this.layers.length > 1);
  }
}
