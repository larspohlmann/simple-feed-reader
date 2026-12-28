import { Injectable } from '@angular/core';
import { ElementScrollHost } from '../app/shared/scroll-host/scroll-host';
import type { ScrollHost } from '../app/shared/scroll-host/scroll-host';
import { ScrollHosts } from '../app/shared/scroll-host/scroll-hosts.service';
import { SpringJump } from '../app/shared/scroll-host/spring-jump.service';

/** Make an element's scrollTop a plain settable value, since jsdom does no layout. */
export function trackScrollTop(element: HTMLElement): { top: number } {
  const state = { top: 0 };
  Object.defineProperty(element, 'scrollTop', {
    configurable: true,
    get: () => state.top,
    set: (value: number) => {
      state.top = value;
    },
  });
  return state;
}

/** Give every element a box: jsdom lays none out, and one without a box counts as not displayed. Returns the restore. */
export function layOutElements(): () => void {
  const spy = jest
    .spyOn(Element.prototype, 'getBoundingClientRect')
    .mockReturnValue({ top: 0, bottom: 10, width: 300, height: 10 } as DOMRect);
  return () => spy.mockRestore();
}

/** Give `element` a box, since jsdom lays none out. */
export function placeAt(element: HTMLElement, top: number, height: number): void {
  element.getBoundingClientRect = () =>
    ({ top, bottom: top + height, width: 300, height }) as DOMRect;
}

/** Give `element` the empty box of one that is not displayed. */
export function hide(element: HTMLElement): void {
  element.getBoundingClientRect = () => ({ top: 0, bottom: 0, width: 0, height: 0 }) as DOMRect;
}

/** Make the document the page scroller with a settable offset; undo with `restorePageScroll`. */
export function trackPageScrollTop(): { top: number } {
  const root = document.documentElement;
  Object.defineProperty(document, 'scrollingElement', { value: root, configurable: true });
  return trackScrollTop(root);
}

/** Give the page a height, since jsdom does no layout; undo with `restorePageScroll`. */
export function stubPageHeight(height: number): void {
  Object.defineProperty(document.documentElement, 'scrollHeight', {
    value: height,
    configurable: true,
  });
}

/** Remove what `trackPageScrollTop` and `stubPageHeight` installed, so no later spec inherits it. */
export function restorePageScroll(): void {
  delete (document as unknown as { scrollingElement?: Element }).scrollingElement;
  const root = document.documentElement as unknown as { scrollTop?: number; scrollHeight?: number };
  delete root.scrollTop;
  delete root.scrollHeight;
}

export function scrollerOf(fixture: { nativeElement: unknown }): HTMLElement {
  return (fixture.nativeElement as HTMLElement).querySelector('.scroller') as HTMLElement;
}

/** jsdom ships no `CSS` namespace; the ids under test need no escaping. Returns the restore. */
export function stubCssEscape(): () => void {
  const globals = globalThis as unknown as { CSS?: { escape: (value: string) => string } };
  const previous = globals.CSS;
  globals.CSS = { escape: (value) => value };
  return () => {
    globals.CSS = previous;
  };
}

export function elementScrollHost(element: HTMLElement): ElementScrollHost {
  return new ElementScrollHost(element, (run) => run());
}

/** For specs that drive the list's scroller as an element: jsdom has no page scroll (#2038). */
@Injectable()
export class ElementBackedScrollHosts extends ScrollHosts {
  override forPage(content: HTMLElement): ScrollHost {
    return this.forElement(content);
  }
}

/** Records the jumps a component asks for, which never arrive: jsdom does no layout. */
export function spyOnSpringJump(): jest.SpyInstance<
  Promise<void>,
  Parameters<SpringJump['start']>
> {
  return jest
    .spyOn(SpringJump.prototype, 'start')
    .mockReturnValue(new Promise<void>(() => undefined));
}
