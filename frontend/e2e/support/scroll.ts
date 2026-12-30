import { expect, Page } from '@playwright/test';

/** The reader's list scrolls the document (#2038). */
export function pageScrollY(page: Page): Promise<number> {
  return page.evaluate(() => window.scrollY);
}

export function pageScrollHeight(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollHeight);
}

/** Waits for the fonts: one swapped in later moves the text, and scroll anchoring the page with it (#3347). */
export async function scrollPageTo(page: Page, top: number): Promise<void> {
  await page.evaluate(async (to) => {
    await document.fonts.ready;
    window.scrollTo({ top: to, behavior: 'instant' });
  }, top);
  await expect.poll(() => pageScrollY(page)).toBe(top);
}

/** Scrolls the page to its last offset and returns it. */
export async function scrollPageToEnd(page: Page): Promise<number> {
  const end = (await pageScrollHeight(page)) - (await page.evaluate(() => window.innerHeight));
  await scrollPageTo(page, end);
  return end;
}

/** The text of the first `selector` match whose top is in the middle third, so clicking it scrolls nothing into view. */
export function textInView(page: Page, selector: string): Promise<string> {
  return page.evaluate((query) => {
    const third = window.innerHeight / 3;
    const visible = Array.from(document.querySelectorAll<HTMLElement>(query)).find((element) => {
      const { top } = element.getBoundingClientRect();
      return top > third && top < 2 * third;
    });
    return visible?.textContent?.trim() ?? '';
  }, selector);
}

export function rowTitleInView(page: Page): Promise<string> {
  return textInView(page, 'app-entry-row .title');
}

export interface TouchPoint {
  readonly x: number;
  readonly y: number;
}

/** A one-finger drag on the first match of `selector`, from `from` through `to`, not yet lifted.
 *  Plain events, as Playwright's WebKit lets no page construct a `Touch`. */
export async function touchDrag(
  page: Page,
  selector: string,
  from: TouchPoint,
  to: TouchPoint,
): Promise<void> {
  await page
    .locator(selector)
    .first()
    .evaluate(
      (target, points) => {
        const fire = (type: string, point: { x: number; y: number }): void => {
          const touch = { identifier: 1, target, clientX: point.x, clientY: point.y };
          const event = new Event(type, { bubbles: true, cancelable: true });
          target.dispatchEvent(Object.assign(event, { touches: [touch] }));
        };
        const midway = {
          x: (points.from.x + points.to.x) / 2,
          y: (points.from.y + points.to.y) / 2,
        };
        fire('touchstart', points.from);
        fire('touchmove', midway);
        fire('touchmove', points.to);
      },
      { from, to },
    );
}

export async function liftTouch(page: Page, selector: string): Promise<void> {
  await page
    .locator(selector)
    .first()
    .evaluate((target) =>
      target.dispatchEvent(
        Object.assign(new Event('touchend', { bubbles: true }), { touches: [] }),
      ),
    );
}

/** How far `dragBack` moves the layer it drags. */
export const BACK_DRAG_PX = 240;

/** A finger drags `selector` far enough to the right to go back once it lifts. */
export async function dragBack(page: Page, selector: string): Promise<void> {
  await touchDrag(page, selector, { x: 20, y: 200 }, { x: 20 + BACK_DRAG_PX, y: 210 });
}

/** Goes back and collects each selector's `edge` in every frame while the uncovered layer is still pinned. */
export async function edgesWhileGoingBack(
  page: Page,
  selectors: readonly string[],
  edge: 'top' | 'left',
): Promise<number[][]> {
  const positions = page.evaluate(
    ({ selectors, edge }) =>
      new Promise<number[][]>((resolve) => {
        const seen: number[][] = [];
        const sample = (): void => {
          const uncovered = document.querySelector('.main > .page-pinned:not(.page-covered)');
          if (uncovered) {
            seen.push(
              selectors.map(
                (selector) => document.querySelector(selector)!.getBoundingClientRect()[edge],
              ),
            );
          }
          if (!uncovered && seen.length > 0) resolve(seen);
          else requestAnimationFrame(sample);
        };
        sample();
      }),
    { selectors, edge },
  );
  await page.evaluate(() => history.back());
  return positions;
}
