import {
  booleanAttribute,
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  input,
  viewChild,
} from '@angular/core';

let nextId = 0;

/**
 * The frame every interrupt surface renders inside: a centred card, capped at
 * 90dvh with its body scrolling. Owns the heading, the scrolling body and the
 * footer row, so a dialog's own stylesheet carries only what is specific to it.
 *
 * A dialog stays a card on a phone too — a short confirm has no business filling
 * the screen. A panel whose content needs the whole screen there (discover, the
 * add-feed and social import dialogs) opts in with `fillOnMobile`.
 *
 * Width is the one dimension that legitimately varies per consumer, so it is
 * read from --panel-w rather than being an input — that keeps it in the
 * stylesheet where the rest of the sizing lives.
 */
@Component({
  selector: 'app-overlay-panel',
  templateUrl: './overlay-panel.component.html',
  styleUrl: './overlay-panel.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OverlayPanelComponent {
  /**
   * Named `heading`, not `title`: an input called `title` on a component host
   * collides with the native attribute and would render a stray browser
   * tooltip over every dialog.
   */
  readonly heading = input.required<string>();

  /**
   * Where the heading sits in the document outline. A dialog opens over a page
   * that already has its own `h1`, so 2 is right for every one of them. A panel
   * that *is* the page — discover, a route rather than an overlay — has to
   * supply the `h1` itself, or the page has none and its section headings rank
   * level with the title.
   */
  readonly headingLevel = input<1 | 2>(2);

  /** Opt into the full-screen phone layout; an ordinary dialog stays a centred card. */
  readonly fillOnMobile = input(false, { transform: booleanAttribute });

  /** The scrolling body, for a consumer that jumps within it. */
  readonly body = viewChild.required<ElementRef<HTMLElement>>('body');

  /** Ties the panel to its heading; unique so several panels can coexist. */
  protected readonly headingId = `overlay-panel-heading-${nextId++}`;
}
