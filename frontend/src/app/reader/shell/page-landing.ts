import { DOCUMENT } from '@angular/common';
import { DestroyRef, NgZone, inject } from '@angular/core';
import type { PageLayer } from '../../shared/scroll-host/page-layer';
import type { ScrollHost } from '../../shared/scroll-host/scroll-host';
import { PageOffsetHold, USER_TAKEOVER_EVENTS } from './page-offset-hold';

/** How long a layer stays pinned over the page already at its offset. */
export const LANDING_MS = 300;

/** Gives the page back to an article beneath another with no blank frame (#2969): iOS WebKit learns of
 *  a written offset some frames late, and tiles a layer that joins the flow before that for the old one.
 *  So the page takes the offset first, beneath the pinned layer, which joins the flow once LANDING_MS
 *  pass or the reader takes the page. Built in an injection context. */
export class PageLanding {
  private readonly document = inject(DOCUMENT);
  private readonly view = this.document.defaultView ?? window;
  private readonly zone = inject(NgZone);
  private layer: PageLayer | null = null;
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
    this.document.body.style.minHeight = `${layer.documentBottom}px`;
    this.offsetHold.handOff({ from, to: layer.pinnedTop });
    this.zone.runOutsideAngular(() => {
      this.timer = this.view.setTimeout(() => this.finish(), LANDING_MS);
    });
  }

  /** Puts a landing layer into the flow now. */
  finish(): void {
    if (!this.layer) return;
    this.view.clearTimeout(this.timer);
    this.page.scrollTop = this.layer.unpin();
    this.document.body.style.minHeight = '';
    this.layer = null;
  }
}
