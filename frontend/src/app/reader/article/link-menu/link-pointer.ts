import type { ArticleLinkMenu } from './article-link-menu.service';
import { LAST_LINE } from './bubble-lifetime';
import { findInlineLink } from './inline-link';

type PointedLinkMenu = Pick<ArticleLinkMenu, 'point' | 'leave'>;

/** Tells the menu which link in `region` a mouse or the keyboard is on. */
export class LinkPointer {
  private readonly listeners = new AbortController();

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
  }

  private onPointerOver(event: PointerEvent): void {
    if (event.buttons !== 0) return;
    const link = this.findCrossedLink(event);
    if (link !== null) this.menu.point(link, lineIndexAt(link, event));
  }

  private onPointerOut(event: PointerEvent): void {
    if (this.findCrossedLink(event) !== null) this.menu.leave();
  }

  private onFocusIn({ target }: FocusEvent): void {
    const link = findInlineLink(target, this.region);
    if (link?.matches(':focus-visible')) this.menu.point(link, LAST_LINE);
  }

  private onFocusOut({ target }: FocusEvent): void {
    if (findInlineLink(target, this.region) !== null) this.menu.leave();
  }

  /** The link whose edge a mouse crosses; a move between the parts of one link crosses none. */
  private findCrossedLink(event: PointerEvent): HTMLAnchorElement | null {
    if (event.pointerType !== 'mouse') return null;
    const link = findInlineLink(event.target, this.region);
    return link?.contains(event.relatedTarget as Node | null) ? null : link;
  }
}

function lineIndexAt(link: HTMLAnchorElement, { clientX, clientY }: PointerEvent): number {
  const index = Array.from(link.getClientRects()).findIndex(
    ({ left, right, top, bottom }) =>
      clientX >= left && clientX <= right && clientY >= top && clientY <= bottom,
  );
  return index === -1 ? LAST_LINE : index;
}
