import { DOCUMENT } from '@angular/common';
import { NgZone, Signal, computed, effect, inject, signal } from '@angular/core';
import { isOnScreen } from '../../../shared/is-on-screen';
import { leadsToReadablePage } from './inline-link';

export const BUBBLE_SHOW_MS = 300;
/** Long enough to cross the gap between a link and its bubble. */
export const BUBBLE_HIDE_MS = 400;
/** A link's last line, for `at()`; also what `findIndex` answers for a pointer on none of its lines. */
export const LAST_LINE = -1;

export interface PointedLink {
  readonly link: HTMLAnchorElement;
  readonly line: DOMRect;
}

/** A link the pointer or the focus is on, by the line of its text. */
interface Target {
  readonly link: HTMLAnchorElement;
  readonly lineIndex: number;
}

/** When the bubble beside a pointed link comes and goes. Create in an injection context. */
export class BubbleLifetime {
  private readonly document = inject(DOCUMENT);
  private readonly zone = inject(NgZone);
  private readonly shown = signal<PointedLink | null>(null);
  private timer: ReturnType<typeof setTimeout> | undefined;
  private awaited: Target | null = null;
  private button: HTMLElement | null = null;

  readonly pointed = computed(() => (this.allowed() ? this.shown() : null));

  constructor(private readonly allowed: Signal<boolean>) {
    effect((onCleanup) => {
      if (!allowed()) return;
      const following = this.followPage();
      onCleanup(() => {
        following.abort();
        this.dismiss();
      });
    });
  }

  point(link: HTMLAnchorElement, lineIndex: number): void {
    if (!this.allowed() || this.hasFocus() || !leadsToReadablePage(link)) return;
    this.stay();
    if (this.shown()?.link !== link) this.awaitRest({ link, lineIndex });
  }

  leave(): void {
    if (this.hasFocus()) return;
    this.stay();
    this.timer = setTimeout(() => this.dismiss(), BUBBLE_HIDE_MS);
  }

  stay(): void {
    clearTimeout(this.timer);
    this.awaited = null;
  }

  /** The bubble's button has the focus: only the focus can leave the bubble now. */
  holdFocus(button: HTMLElement): void {
    this.button = button;
    this.stay();
  }

  /** The focus goes back while the link still counts as pointed at, so it does not point anew. */
  dismiss(): void {
    if (this.hasFocus()) this.shown()?.link.focus({ preventScroll: true });
    this.stay();
    this.shown.set(null);
  }

  private hasFocus(): boolean {
    return this.button !== null && this.document.activeElement === this.button;
  }

  private awaitRest(target: Target): void {
    this.awaited = target;
    this.timer = setTimeout(() => this.show(target), BUBBLE_SHOW_MS);
  }

  private show({ link, lineIndex }: Target): void {
    this.awaited = null;
    const line = Array.from(link.getClientRects()).at(lineIndex);
    this.shown.set(
      line !== undefined && link.isConnected && isOnScreen(line) ? { link, line } : null,
    );
  }

  private followPage(): AbortController {
    const listeners = new AbortController();
    const options = { capture: true, passive: true, signal: listeners.signal };
    this.zone.runOutsideAngular(() => {
      this.document.addEventListener('scroll', () => this.onScroll(), options);
      this.document.addEventListener('pointerover', () => this.dismissOrphan(), options);
    });
    return listeners;
  }

  /** The bubble stands at a fixed place on screen, so its link scrolls away from it. */
  private onScroll(): void {
    const awaited = this.awaited;
    this.dismiss();
    if (awaited !== null) this.awaitRest(awaited);
  }

  private dismissOrphan(): void {
    if (this.shown()?.link.isConnected === false) this.dismiss();
  }
}
