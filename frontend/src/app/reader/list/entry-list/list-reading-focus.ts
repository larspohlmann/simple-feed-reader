import { Injector, NgZone, Signal, effect, inject } from '@angular/core';
import { LIST_FOCUS_CURVE } from '../../article/reading/reading-focus';
import { bindReadingFocus } from '../../article/reading/reading-focus-binding';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { ListItem } from '../../state/list-item';
import { Selection } from '../../query/query';

export interface ListReadingFocusOptions {
  readonly scroller: () => ScrollHost | undefined;
  readonly rendered: Signal<ListItem[]>;
  readonly items: Signal<ListItem[]>;
  readonly selection: Signal<Selection>;
}

/** Binds the reading-focus dimming to the list scroller. Built in a field
 *  initializer, so its effects are created there. */
export class ListReadingFocus {
  private readonly zone = inject(NgZone);

  // (Re)build the applier when the scroller element appears or swaps (skeleton ->
  // list, list <-> magazine). Its constructor runs the first pass and starts
  // observing; nothing here enumerates the causes of a later geometry change.
  private readonly focus = bindReadingFocus(() => {
    const scroller = this.options.scroller();
    if (!scroller) return undefined;
    return {
      scroller,
      blocks: () =>
        (Array.from(scroller.content.children) as HTMLElement[]).filter(
          (child) => !child.classList.contains('foot'),
        ),
      curve: LIST_FOCUS_CURVE,
      runOutsideZone: (run) => this.zone.runOutsideAngular(run),
    };
  }, inject(Injector));

  // The input with no geometric signature: the rendered set (a load, a view
  // switch's retained rows (#254, #462), a fully revealed append — the scroll
  // listener covers the reveal steps in between).
  private readonly _pushReadingFocus = effect(() => {
    const rendered = this.options.rendered();
    this.options.selection();
    if (rendered === this.options.items()) this.focus.refresh();
  });

  constructor(private readonly options: ListReadingFocusOptions) {}
}
