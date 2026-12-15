import { Signal, inject, signal } from '@angular/core';

/** The class a pinned layer carries; the reader shell's stylesheet fixes it in place. */
export const PAGE_PINNED_CLASS = 'page-pinned';
/** The class a layer keeps once a layer has covered it: its slide-in is over and never runs again (#2788). */
export const PAGE_ENTERED_CLASS = 'page-entered';
/** The class a layer carries while a gesture moves it; the layers pinned beneath it are painted then. */
export const PAGE_MOVING_CLASS = 'page-moving';
/** The class a pinned layer carries once it is on top again, until it joins the flow (#2969). */
export const PAGE_LANDING_CLASS = 'page-landing';
/** How far the page had scrolled into a pinned layer; its pinned box is shifted up by it. */
export const PAGE_PIN_TOP = '--page-pin-top';
/** How far a leading layer's content starts below its top; it pads that much above its content. */
export const PAGE_LEAD = '--page-lead';

const NEVER_COVERED = signal(false).asReadonly();

/** One of the reader's page-sized layers, the list or a full-screen article (#2038): in the
 *  page's flow while it owns the page, pinned at its own offset while a layer above does. */
export class PageLayer {
  private top: number | null = null;
  private documentTop = 0;
  private leadTop = 0;
  private readonly coveredState = signal(false);
  /** Whether a layer above owns the page, or this one is on its way out. */
  readonly covered = this.coveredState.asReadonly();

  constructor(readonly element: HTMLElement) {}

  get pinned(): boolean {
    return this.top !== null;
  }

  /** The page offset the layer is held at, and takes again when unpinned. */
  get pinnedTop(): number {
    return this.top ?? 0;
  }

  /** The page offset at which the layer's content starts. */
  get lead(): number {
    return this.leadTop;
  }

  /** How far down the document the pinned layer reaches. */
  get documentBottom(): number {
    return this.documentTop + this.element.offsetHeight;
  }

  leadBy(lead: number): void {
    this.leadTop = lead;
    this.element.style.setProperty(PAGE_LEAD, `${lead}px`);
  }

  /** Out of the flow, showing exactly what it showed with the page at `top`. */
  pinAt(top: number): void {
    if (!this.pinned) {
      this.documentTop = this.element.getBoundingClientRect().top + top;
      this.element.classList.add(PAGE_PINNED_CLASS, PAGE_ENTERED_CLASS);
    }
    this.hold(top);
    this.coveredState.set(true);
  }

  moveTo(top: number): void {
    if (this.top !== null) this.hold(top);
  }

  /** On top again, though still pinned while the page takes its offset. */
  land(): void {
    this.element.classList.add(PAGE_LANDING_CLASS);
    this.coveredState.set(false);
  }

  /** Back into the flow; returns the offset the page must take in the same task. */
  unpin(): number {
    const top = this.pinnedTop;
    this.top = null;
    this.coveredState.set(false);
    this.element.classList.remove(PAGE_PINNED_CLASS, PAGE_LANDING_CLASS);
    this.element.style.removeProperty(PAGE_PIN_TOP);
    return top;
  }

  startMoving(): void {
    this.element.classList.add(PAGE_MOVING_CLASS);
  }

  stopMoving(): void {
    this.element.classList.remove(PAGE_MOVING_CLASS);
  }

  private hold(top: number): void {
    this.top = top;
    this.element.style.setProperty(PAGE_PIN_TOP, `${top - this.documentTop}px`);
  }
}

/** `PageLayer.covered` of the layer around; false where there is none, as in the split view.
 *  Call from an injection context. */
export function injectCovered(): Signal<boolean> {
  return inject(PageLayer, { optional: true })?.covered ?? NEVER_COVERED;
}
