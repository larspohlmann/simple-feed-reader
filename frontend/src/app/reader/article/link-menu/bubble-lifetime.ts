import { DOCUMENT } from '@angular/common';
import { NgZone, Signal, computed, effect, inject, signal } from '@angular/core';

export const BUBBLE_SHOW_MS = 300;
/** Long enough to cross the gap between a link and its bubble. */
export const BUBBLE_HIDE_MS = 200;

export interface PointedLink {
  readonly link: HTMLAnchorElement;
  readonly line: DOMRect;
}

/** When the bubble beside a pointed link comes and goes. Create in an injection context. */
export class BubbleLifetime {
  private readonly document = inject(DOCUMENT);
  private readonly zone = inject(NgZone);
  private readonly shown = signal<PointedLink | null>(null);
  private timer: ReturnType<typeof setTimeout> | undefined;

  readonly pointed = computed(() => (this.allowed() ? this.shown() : null));

  constructor(private readonly allowed: Signal<boolean>) {
    effect((onCleanup) => {
      if (!allowed()) return;
      const scrolling = this.dismissOnScroll();
      onCleanup(() => {
        scrolling.abort();
        this.dismiss();
      });
    });
  }

  point(pointed: PointedLink): void {
    if (!this.allowed()) return;
    this.stay();
    if (this.shown()?.link === pointed.link) return;
    this.timer = setTimeout(
      () => this.shown.set(pointed.link.isConnected ? pointed : null),
      BUBBLE_SHOW_MS,
    );
  }

  leave(): void {
    this.stay();
    this.timer = setTimeout(() => this.shown.set(null), BUBBLE_HIDE_MS);
  }

  stay(): void {
    clearTimeout(this.timer);
  }

  dismiss(): void {
    this.stay();
    this.shown.set(null);
  }

  /** The bubble stands at a fixed place on screen, so its link scrolls away from it. */
  private dismissOnScroll(): AbortController {
    const listeners = new AbortController();
    this.zone.runOutsideAngular(() =>
      this.document.addEventListener('scroll', () => this.dismiss(), {
        capture: true,
        passive: true,
        signal: listeners.signal,
      }),
    );
    return listeners;
  }
}
