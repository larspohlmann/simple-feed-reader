import type { ArticleLinkMenu } from './article-link-menu.service';
import { findInlineLink } from './inline-link';

type PointedLinkMenu = Pick<ArticleLinkMenu, 'pointed' | 'point' | 'leave' | 'stay'>;

/** Tells the menu which link in `region` a mouse or the keyboard is on. */
export class LinkPointer {
  private readonly listeners = new AbortController();
  private frame = 0;

  constructor(
    private readonly region: HTMLElement,
    private readonly menu: PointedLinkMenu,
  ) {
    const { signal } = this.listeners;
    region.addEventListener('pointerover', (event) => this.onPointerOver(event), { signal });
    region.addEventListener('pointerout', (event) => this.onPointerOut(event), { signal });
    region.addEventListener('focusin', (event) => this.onFocusIn(event), { signal });
    region.addEventListener('focusout', (event) => this.onFocusOut(event), { signal });
  }

  release(): void {
    this.listeners.abort();
    cancelAnimationFrame(this.frame);
  }

  private onPointerOver(event: PointerEvent): void {
    const link = this.findCrossedLink(event);
    if (link !== null) this.pointAt(link, lineAt(link, event));
  }

  private onPointerOut(event: PointerEvent): void {
    if (this.findCrossedLink(event) !== null) this.menu.leave();
  }

  private onFocusIn({ target }: FocusEvent): void {
    const link = findInlineLink(target, this.region);
    if (link === null) return;
    if (this.menu.pointed()?.link === link) {
      this.menu.stay();
      return;
    }
    // The browser scrolls a focused link into view only after this event.
    this.frame = requestAnimationFrame(() => {
      if (link.matches(':focus-visible')) this.pointAt(link, lastLine(link));
    });
  }

  private onFocusOut({ target }: FocusEvent): void {
    cancelAnimationFrame(this.frame);
    if (findInlineLink(target, this.region) !== null) this.menu.leave();
  }

  /** The link whose edge a mouse crosses; a move between the parts of one link crosses none. */
  private findCrossedLink(event: PointerEvent): HTMLAnchorElement | null {
    if (event.pointerType !== 'mouse') return null;
    const link = findInlineLink(event.target, this.region);
    return link?.contains(event.relatedTarget as Node | null) ? null : link;
  }

  private pointAt(link: HTMLAnchorElement, line: DOMRect | undefined): void {
    if (line !== undefined) this.menu.point(link, line);
  }
}

function lineAt(link: HTMLAnchorElement, { clientX, clientY }: PointerEvent): DOMRect | undefined {
  const underPointer = Array.from(link.getClientRects()).find(
    ({ left, right, top, bottom }) =>
      clientX >= left && clientX <= right && clientY >= top && clientY <= bottom,
  );
  return underPointer ?? lastLine(link);
}

function lastLine(link: HTMLAnchorElement): DOMRect | undefined {
  return Array.from(link.getClientRects()).at(-1);
}
