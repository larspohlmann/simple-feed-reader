import { Locator } from '@playwright/test';

export function fontSizeOf(title: Locator): Promise<number> {
  return title.evaluate((element) => parseFloat(getComputedStyle(element).fontSize));
}

/** How far the title's text reaches past its box: nothing where all of it shows. */
export function overflowOf(title: Locator): Promise<{ x: number; y: number }> {
  return title.evaluate((element) => ({
    x: element.scrollWidth - element.clientWidth,
    y: element.scrollHeight - element.clientHeight,
  }));
}

/** The lines the title would take at `size`, a token such as `var(--fs-xl)`. */
export function linesAtSize(title: Locator, size: string): Promise<number> {
  return title.evaluate((element, fontSize) => {
    const probe = element.cloneNode(true) as HTMLElement;
    probe.style.fontSize = fontSize;
    element.after(probe);
    const lines = Math.round(probe.clientHeight / parseFloat(getComputedStyle(probe).lineHeight));
    probe.remove();
    return lines;
  }, size);
}
