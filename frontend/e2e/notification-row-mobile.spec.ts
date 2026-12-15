import { expect, Locator, Page, test } from '@playwright/test';
import { presetLocalStorage, STUB_PROFILE } from './support/auth';
import { rightEdge } from './support/geometry';
import { stubOneFeedReader } from './support/reader';

const PHONE_WIDTHS = [320, 390];
const LANGUAGES = ['en', 'de', 'fr', 'es'];

/** About twenty characters at the notifications' small size: below it a message breaks every word or two. */
const READABLE_MESSAGE_WIDTH = 130;

interface Notification {
  name: string;
  /** Stubs what raises the notification, opens the reader and returns the notification's row. */
  raise(page: Page): Promise<Locator>;
}

const NOTIFICATIONS: Notification[] = [
  {
    name: 'refresh banner',
    raise: async (page) => {
      await page.route('**/api/refresh**', (route) =>
        route.fulfill({
          json: { status: 'partial', progress: { done: 0, total: 5 }, remaining: 5 },
        }),
      );
      await page.goto('/?view=all');
      await page.locator('.list-header .refresh').click();
      return page.locator('.fetch-banner');
    },
  },
  {
    name: 'empty-catalog warning',
    raise: async (page) => {
      await page.route(/\/api\/me(?:[?#]|$)/, (route) =>
        route.fulfill({ json: { ...STUB_PROFILE, roles: ['ROLE_USER', 'ROLE_ADMIN'] } }),
      );
      await page.goto('/?view=all');
      return page.getByTestId('catalog-empty-warning');
    },
  },
  {
    name: 'error banner',
    raise: async (page) => {
      await page.route(/\/api\/entries(?:[?#]|$)/, (route) => route.abort('internetdisconnected'));
      await page.goto('/?view=all');
      return page.locator('app-error-banner .banner');
    },
  },
  {
    name: 'toast with an action',
    raise: async (page) => {
      let polls = 0;
      await page.route('**/api/recommendations/runs/**', (route) =>
        route.fulfill({
          json: {
            status: polls++ === 0 ? 'running' : 'completed',
            batchesTotal: 1,
            batchesDone: 0,
            error: null,
            background: false,
            streamedChars: 0,
          },
        }),
      );
      await page.goto('/?view=all');
      const toast = page.locator('app-toast .toast');
      await expect(toast.locator('.act')).toBeVisible({ timeout: 15_000 });
      return toast;
    },
  },
];

async function countLines(control: Locator): Promise<number> {
  return control.evaluate((element) => {
    const label = document.createRange();
    label.selectNodeContents(element);
    const tops = Array.from(label.getClientRects())
      .filter((rect) => rect.width > 0)
      .map((rect) => Math.round(rect.top));
    return new Set(tops).size;
  });
}

/** The width the row's longest text run takes on screen, whichever element holds it. */
async function measureMessageWidth(row: Locator): Promise<number> {
  return row.evaluate((element) => {
    const texts = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    let message: Node | null = null;
    while (texts.nextNode()) {
      const length = texts.currentNode.textContent!.trim().length;
      if (length > (message?.textContent?.trim().length ?? 0)) message = texts.currentNode;
    }
    const range = document.createRange();
    range.selectNodeContents(message!);
    return range.getBoundingClientRect().width;
  });
}

for (const { name, raise } of NOTIFICATIONS) {
  for (const width of PHONE_WIDTHS) {
    for (const language of LANGUAGES) {
      test(`the ${name} keeps its message and controls whole at ${width}px in ${language}`, async ({
        page,
      }) => {
        await page.setViewportSize({ width, height: 844 });
        await presetLocalStorage(page, { 'sfr.lang': language });
        await stubOneFeedReader(page, 'Fixture feed');
        const row = await raise(page);
        await expect(row).toBeVisible();
        await page.evaluate(() => document.fonts.ready);

        expect(await measureMessageWidth(row)).toBeGreaterThan(READABLE_MESSAGE_WIDTH);
        const controls = await row.locator('button, a').all();
        expect(controls.length).toBeGreaterThan(0);
        const rowRight = await rightEdge(row);
        for (const control of controls) {
          expect(await countLines(control)).toBe(1);
          // The refresh banner's close button reaches into the padding, for its tap target.
          expect(await rightEdge(control)).toBeLessThanOrEqual(rowRight);
        }
      });
    }
  }
}
