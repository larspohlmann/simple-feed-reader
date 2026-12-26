import { Locator } from '@playwright/test';

export function fontSizeOf(title: Locator): Promise<number> {
  return title.evaluate((element) => parseFloat(getComputedStyle(element).fontSize));
}

export function linesOf(title: Locator): Promise<number> {
  return title.evaluate((element) =>
    Math.round(element.clientHeight / parseFloat(getComputedStyle(element).lineHeight)),
  );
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
