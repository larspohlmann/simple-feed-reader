import { DOCUMENT } from '@angular/common';
import { DestroyRef, NgZone, inject } from '@angular/core';
import type { PageLayer } from '../../shared/scroll-host/page-layer';
import type { ScrollHost } from '../../shared/scroll-host/scroll-host';
import { PageOffsetHold, USER_TAKEOVER_EVENTS } from './page-offset-hold';

/** How long a layer stays pinned over the page already at its offset. */
export const LANDING_MS = 300;

/** iOS WebKit blanks an article that joins the flow in the frame its offset is written (#2969): so it
 *  stays pinned while the page takes the offset, until LANDING_MS pass or the reader takes the page.
 *  Built in an injection context. */
export class PageLanding {
  private readonly view = inject(DOCUMENT).defaultView ?? window;
  private readonly zone = inject(NgZone);
  private layer: PageLayer | null = null;
  /** The layers' container: pinned, they give it no height, and what sticks beside them needs it. */
  private container: HTMLElement | null = null;
  private timer = 0;

  constructor(
    private readonly page: ScrollHost,
    private readonly offsetHold: PageOffsetHold,
  ) {
    const listening = new AbortController();
    inject(DestroyRef).onDestroy(() => listening.abort());
    const options = { passive: true, capture: true, signal: listening.signal };
    this.zone.runOutsideAngular(() =>
      [...USER_TAKEOVER_EVENTS, 'touchmove'].forEach((type) =>
        this.view.addEventListener(type, () => this.finish(), options),
      ),
    );
  }

  /** Moves the page from `from` to the offset of the pinned `layer`, now on top. */
  start(layer: PageLayer, from: number): void {
    this.layer = layer;
    layer.land();
    this.container = layer.element.parentElement;
    this.container?.style.setProperty('min-height', `${layer.element.offsetHeight}px`);
    this.offsetHold.handOff({ from, to: layer.pinnedTop });
    this.zone.runOutsideAngular(() => {
      this.timer = this.view.setTimeout(() => this.finish(), LANDING_MS);
    });
  }

  /** Puts a landing layer into the flow now. */
  finish(): void {
    if (!this.layer) return;
    this.view.clearTimeout(this.timer);
    const top = this.layer.unpin();
    if (!this.offsetHold.scrolledAwayFrom(top)) this.page.scrollTop = top;
    this.container?.style.removeProperty('min-height');
    this.layer = this.container = null;
  }
}
