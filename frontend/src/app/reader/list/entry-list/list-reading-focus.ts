import { DestroyRef, NgZone, Signal, computed, effect, inject } from '@angular/core';
import { LIST_FOCUS_CURVE } from '../../article/reading/reading-focus';
import { ReadingFocusApplier } from '../../article/reading/reading-focus-applier';
import { ReadingFocusService } from '../../../core/preferences/reading-focus.service';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { LayoutService } from '../../layout.service';
import { ListItem } from '../../state/list-item';
import { Selection } from '../../query/query';

export interface ListReadingFocusOptions {
  readonly scroller: () => ScrollHost | undefined;
  readonly rendered: Signal<ListItem[]>;
  readonly items: Signal<ListItem[]>;
  readonly selection: Signal<Selection>;
  readonly reduceMotion: boolean;
}

/** Binds the reading-focus dimming to the list scroller. Built in a field
 *  initializer, so its effects are created there. */
export class ListReadingFocus {
  private readonly readingFocus = inject(ReadingFocusService);
  private readonly screen = inject(LayoutService);
  private readonly zone = inject(NgZone);
  private applier?: ReadingFocusApplier;
  private readonly active = computed(
    () => this.readingFocus.enabled() && !this.screen.isWide() && !this.options.reduceMotion,
  );

  // (Re)build the applier when the scroller element appears or swaps (skeleton ->
  // list, list <-> magazine), and only while reading focus is active. Its constructor
  // runs the first pass and starts observing; nothing here enumerates the causes of a
  // later geometry change.
  private readonly _bindReadingFocus = effect(() => {
    const scroller = this.options.scroller();
    const active = this.active();
    if (!active) this.applier?.clear();
    this.applier?.destroy();
    this.applier = undefined;
    if (!scroller || !active) return;
    this.applier = new ReadingFocusApplier({
      scroller,
      blocks: () =>
        (Array.from(scroller.content.children) as HTMLElement[]).filter(
          (child) => !child.classList.contains('foot'),
        ),
      curve: LIST_FOCUS_CURVE,
      isActive: () => this.active(),
      runOutsideZone: (run) => this.zone.runOutsideAngular(run),
    });
  });

  // The inputs with no geometric signature: the enable gate and the rendered set
  // (a load, a view switch's retained rows (#254, #462), a fully revealed append —
  // the scroll listener covers the reveal steps in between).
  private readonly _pushReadingFocus = effect(() => {
    const enabled = this.readingFocus.enabled();
    const rendered = this.options.rendered();
    this.options.selection();
    const applier = this.applier;
    if (!applier) return;
    if (!enabled) {
      applier.clear();
      return;
    }
    if (rendered === this.options.items()) applier.refresh();
  });

  constructor(private readonly options: ListReadingFocusOptions) {
    inject(DestroyRef).onDestroy(() => this.applier?.destroy());
  }
}
