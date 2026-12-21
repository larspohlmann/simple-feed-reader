import { findInlineLink } from './inline-link';

export const LINK_HOLD_MS = 500;
export const HOLD_SLOP_PX = 10;
/** iOS starts its own text selection shortly after a hold, even once the finger has lifted (#3137). */
export const SELECTION_BLOCK_MS = 300;

const SELECTION_BLOCK_CLASS = 'link-held';

interface Press {
  readonly pointerId: number;
  readonly startX: number;
  readonly startY: number;
  readonly listeners: AbortController;
  readonly timer: ReturnType<typeof setTimeout>;
  held: boolean;
}

/** Reports a link in `region` that a finger rests on, and keeps the rest of that touch from doing anything else. */
export class LinkHold {
  private readonly document: Document;
  private readonly listeners = new AbortController();
  private press: Press | null = null;
  private blocksSelection = false;
  private selectionTimer: ReturnType<typeof setTimeout> | undefined;

  constructor(
    private readonly region: HTMLElement,
    private readonly onHeld: (link: HTMLAnchorElement) => void,
  ) {
    this.document = region.ownerDocument;
    const { signal } = this.listeners;
    region.addEventListener('pointerdown', (event) => this.startPress(event), { signal });
    region.addEventListener('touchmove', (event) => this.consumeWhileHeld(event), {
      signal,
      passive: false,
    });
  }

  release(): void {
    this.listeners.abort();
    this.endPress();
    this.allowSelection();
  }

  private startPress(event: PointerEvent): void {
    if (event.pointerType === 'mouse' || !event.isPrimary) return;
    const link = findInlineLink(event.target, this.region);
    if (link === null) return;
    this.endPress();
    this.press = {
      pointerId: event.pointerId,
      startX: event.clientX,
      startY: event.clientY,
      listeners: this.followPress(),
      timer: setTimeout(() => this.hold(link), LINK_HOLD_MS),
      held: false,
    };
  }

  /** On the document, because a second finger may land outside the region and the sheet covers it after the hold. */
  private followPress(): AbortController {
    const listeners = new AbortController();
    const options = { signal: listeners.signal, capture: true };
    this.document.addEventListener('pointerdown', (event) => this.onNextPointer(event), options);
    this.document.addEventListener('pointermove', (event) => this.onMove(event), options);
    this.document.addEventListener('pointerup', (event) => this.onLift(event), options);
    this.document.addEventListener('pointercancel', (event) => this.onLift(event), options);
    this.document.addEventListener('contextmenu', (event) => event.preventDefault(), options);
    this.document.addEventListener('click', (event) => this.consumeWhileHeld(event), options);
    return listeners;
  }

  private hold(link: HTMLAnchorElement): void {
    if (this.press === null) return;
    if (!link.isConnected) {
      this.endPress();
      return;
    }
    this.press.held = true;
    this.blockSelection();
    this.onHeld(link);
  }

  /** A lift is lost when the page replaces the held link; the next touch proves the finger is gone. */
  private onNextPointer({ isPrimary }: PointerEvent): void {
    this.giveUp();
    if (this.press === null || !isPrimary) return;
    this.endPress();
    this.allowSelection();
  }

  private onMove({ clientX, clientY }: PointerEvent): void {
    if (this.press === null) return;
    const { startX, startY } = this.press;
    if (Math.hypot(clientX - startX, clientY - startY) > HOLD_SLOP_PX) this.giveUp();
  }

  private onLift({ pointerId }: PointerEvent): void {
    const press = this.press;
    if (press === null || pointerId !== press.pointerId) return;
    if (!press.held) {
      this.endPress();
      return;
    }
    clearTimeout(this.selectionTimer);
    this.selectionTimer = setTimeout(() => this.allowSelection(), SELECTION_BLOCK_MS);
    setTimeout(() => {
      if (this.press === press) this.endPress();
    });
  }

  private giveUp(): void {
    if (this.press?.held === false) this.endPress();
  }

  private endPress(): void {
    if (this.press === null) return;
    clearTimeout(this.press.timer);
    this.press.listeners.abort();
    this.press = null;
  }

  private consumeWhileHeld(event: Event): void {
    if (!this.press?.held) return;
    event.preventDefault();
    event.stopPropagation();
  }

  private blockSelection(): void {
    clearTimeout(this.selectionTimer);
    this.blocksSelection = true;
    this.document.documentElement.classList.add(SELECTION_BLOCK_CLASS);
  }

  private allowSelection(): void {
    if (!this.blocksSelection) return;
    clearTimeout(this.selectionTimer);
    this.blocksSelection = false;
    this.document.documentElement.classList.remove(SELECTION_BLOCK_CLASS);
  }
}
