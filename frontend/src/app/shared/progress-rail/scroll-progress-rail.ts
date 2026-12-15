import {
  Injector,
  Signal,
  afterNextRender,
  computed,
  effect,
  inject,
  signal,
  untracked,
} from '@angular/core';
import { injectCovered } from '../scroll-host/page-layer';
import type { ScrollHost } from '../scroll-host/scroll-host';
import { overflowsViewport, scrollProgress } from './scroll-progress';

export interface ScrollProgressRailOptions {
  /** Unset everywhere: the coarse-pointer fallback should an iPhone draw its own indicator (#2038). */
  readonly horizontal?: Signal<boolean>;
  readonly scroller: () => ScrollHost | undefined;
  /** Where the content ends in the scroller's scroll coordinates, or null when unknown. */
  readonly contentBottom: (scroller: ScrollHost) => number | null;
  /** Changes whenever the content's end may have moved; the rail repaints once rendered. */
  readonly layout: Signal<unknown>;
}

/** A scroller's length-and-position cue (#238), for the article and the paged list
 *  alike: the rail (`app-progress-rail`) attaches itself, and `paint()` writes the
 *  fill without change detection (#501). */
export class ScrollProgressRail {
  private readonly injector = inject(Injector);
  private readonly covered = injectCovered();
  private rail?: HTMLElement;

  readonly overflows = signal(false);
  /** Whether the content's end is known; a paged search, with no total, never is. */
  private readonly knowsLength = signal(false);

  readonly horizontal = computed(() => this.options.horizontal?.() ?? false);

  /** By whether a rail can show, not by `overflows`: toggling a classic scrollbar
   *  resizes the content, which could flip `overflows` back and forth. */
  readonly replacesScrollbar = computed(() => !this.horizontal() && this.knowsLength());

  private readonly _paintAfterRender = effect(() => {
    this.options.layout();
    if (this.covered()) return;
    afterNextRender(() => this.paint(), { injector: this.injector });
  });

  private readonly _followScroller = effect((onCleanup) => {
    const scroller = this.options.scroller();
    if (!scroller) {
      this.overflows.set(false);
      this.knowsLength.set(false);
      return;
    }
    const stopListening = scroller.listen(this.paint);
    const stopWatching = scroller.watchResize(this.paint);
    onCleanup(() => {
      stopListening();
      stopWatching();
    });
  });

  constructor(private readonly options: ScrollProgressRailOptions) {}

  attachRail(rail: HTMLElement): void {
    this.rail = rail;
    untracked(() => this.paint());
  }

  detachRail(rail: HTMLElement): void {
    if (this.rail === rail) this.rail = undefined;
  }

  readonly paint = (): void => {
    const scroller = untracked(this.options.scroller);
    if (!scroller) return;
    const bottom = this.options.contentBottom(scroller);
    this.knowsLength.set(bottom !== null);
    const overflows = bottom !== null && overflowsViewport(bottom, scroller.clientHeight);
    this.overflows.set(overflows);
    if (!overflows || !this.rail) return;
    const fraction = scrollProgress(scroller.scrollTop, scroller.clientHeight, bottom);
    this.rail.style.setProperty('--rail-fill', String(fraction * 100));
  };
}
