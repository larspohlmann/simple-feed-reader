import { test, expect, Page } from '@playwright/test';
import type { ReadingLayout } from '../src/app/reader/reading-layout.service';
import { presetLocalStorage } from './support/auth';
import {
  entryDetailJson,
  entryWire,
  readerFailedJson,
  stubEntryStates,
  stubOneFeedReader,
} from './support/reader';
import { pageScrollY, scrollPageTo } from './support/scroll';

/**
 * The muted line above a list's first entry says where the page came from and how long it took
 * (#2797). Hermetic: the list is stubbed with the debug headers the backend sends a covered account,
 * so the spec owns what it asserts on and needs no seeded data or debug setting.
 */

const DESKTOP = { width: 1280, height: 900 };
const PHONE = { width: 375, height: 812 };

const DEBUG_HEADERS = {
  'X-List-Source': 'cache',
  'X-List-Built-At': '2026-12-08T08:41:00Z',
  'X-List-Written-At': '2026-12-08T08:42:00Z',
  'Server-Timing': 'app;dur=6',
};

const LINE = /^\s*cache · built .+ · last written .+ · 6 ms server · [\d,]+ ms total\s*$/;

const ENTRIES = Array.from({ length: 30 }, (_, index) =>
  entryWire({ id: 9101 + index, title: `Source line fixture ${index + 1}`, subscriptionId: 1 }),
);

/** Answers the n-th list request with the n-th header set, and every later one with the last. */
async function stubList(
  page: Page,
  layout: ReadingLayout,
  ...responseHeaders: Record<string, string>[]
) {
  await stubOneFeedReader(page, 'Fixture feed');
  await presetLocalStorage(page, { 'sfr.layout': layout });
  await stubEntryStates(page, ENTRIES);
  await page.route('**/api/entries/mark-read-batch', (route) => route.fulfill({ status: 204 }));
  await page.route('**/api/entries/*/reader', (route) =>
    route.fulfill({ json: readerFailedJson('unextractable') }),
  );
  await page.route('**/api/entries/*/state', (route) => route.fulfill({ json: {} }));
  await page.route(/\/api\/entries\/\d+(?:[?#]|$)/, async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    const id = Number(new URL(route.request().url()).pathname.split('/').pop());
    const entry = ENTRIES.find((each) => each.id === id) ?? ENTRIES[0];
    await route.fulfill({ json: entryDetailJson(entry, '<p>Fixture body.</p>'.repeat(80)) });
  });
  let served = 0;
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const headers = responseHeaders[Math.min(served++, responseHeaders.length - 1)];
      await route.fulfill({ json: { entries: ENTRIES, nextCursor: null }, headers });
    },
  );
}

const sourceLine = (page: Page) => page.locator('.rows > .source-line');

for (const layout of ['list', 'magazine'] as const) {
  for (const [label, viewport] of [
    ['desktop', DESKTOP],
    ['a phone', PHONE],
  ] as const) {
    test(`the ${layout} layout opens with the list's source on ${label}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await stubList(page, layout, DEBUG_HEADERS);
      await page.goto('/');

      await expect(sourceLine(page)).toHaveText(LINE);
      const rows = page.locator(layout === 'magazine' ? '.rows.magazine' : '.rows:not(.magazine)');
      await expect(rows.locator('> :first-child')).toHaveClass(/source-line/);
    });
  }
}

test('a list without the debug headers shows no source line', async ({ page }) => {
  await page.setViewportSize(DESKTOP);
  await stubList(page, 'list', {});
  await page.goto('/');

  await expect(page.getByText('Source line fixture 1', { exact: true })).toBeVisible();
  await expect(sourceLine(page)).toHaveCount(0);
});

test('the source line leaves the place a closed article returns to', async ({ page }) => {
  await page.setViewportSize(DESKTOP);
  await stubList(page, 'list', DEBUG_HEADERS);
  await page.goto('/');
  await expect(sourceLine(page)).toHaveText(LINE);

  await scrollPageTo(page, 600);
  const row = page.locator('.rows').getByText('Source line fixture 12', { exact: true });
  const before = (await row.boundingBox())!.y;

  await row.click();
  const article = page.locator('app-reader-view');
  await expect(article).toContainText('Fixture body.');
  await expect.poll(() => pageScrollY(page)).toBe(0);
  // No hover first: Playwright may scroll the page for it, and the wheel then lands on the list (#3347).
  await page.mouse.wheel(0, 800);
  await expect.poll(() => pageScrollY(page)).toBe(800);
  await page.goBack();
  await expect(article).toHaveCount(0);

  await expect
    .poll(async () => Math.abs((await row.boundingBox())!.y - before))
    .toBeLessThanOrEqual(1);
  await expect(sourceLine(page)).toHaveText(LINE);
});

/** The offset the list's scroll handler last wrote; a reload restores this, not `scrollY`. */
function rememberedListScroll(page: Page): Promise<string | undefined> {
  return page.evaluate(
    () =>
      Object.entries(sessionStorage).find(([key]) =>
        key.startsWith('feed-reader:list-scroll:'),
      )?.[1],
  );
}

const DATABASE_CACHED_HEADERS = {
  'X-List-Source': 'database-cached',
  'Server-Timing': 'app;dur=6',
};

for (const layout of ['list', 'magazine'] as const) {
  test(`a reload whose source line reads longer keeps the ${layout} rows in place on a phone`, async ({
    page,
  }) => {
    await page.setViewportSize(PHONE);
    await stubList(page, layout, DATABASE_CACHED_HEADERS, DEBUG_HEADERS);
    await page.goto('/');
    await expect(sourceLine(page)).toContainText('database · cached now');
    const shortLine = (await sourceLine(page).boundingBox())!.height;

    await scrollPageTo(page, 600);
    const row = page.locator('.rows').getByText('Source line fixture 6', { exact: true });
    const before = (await row.boundingBox())!.y;
    await expect.poll(() => rememberedListScroll(page)).toBe('600');

    await page.reload();
    await expect(sourceLine(page)).toHaveText(LINE);
    await expect
      .poll(async () => Math.abs((await row.boundingBox())!.y - before))
      .toBeLessThanOrEqual(1);
    expect((await sourceLine(page).boundingBox())!.height).toBe(shortLine);
  });
}
