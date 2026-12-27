import { test, expect, Page } from '@playwright/test';
import { nextFrames, settleAnimations } from './support/animations';
import { boxOf, rightEdge } from './support/geometry';
import { entryWire, stubEntryStates, stubOneFeedReader } from './support/reader';
import { pageScrollY, scrollPageTo } from './support/scroll';

/** An open list offers the posts that arrived since it loaded, and loads them only when asked (#3295). */

const FEED_TITLE = 'New posts fixture feed';
const SHOWN_ENTRIES = 30;
const PAGE_SIZE = 100;
const POLL_TICK_MS = 31_000;
const SPACE_3 = 12;

const titleOf = (id: number) => `New posts fixture ${id}`;

interface GrowingList {
  /** Puts this many newer posts on top of the server's list. */
  arrive(count: number): void;
}

/** A list on the server that grows, beside a change marker with the body `readMarker` gives each read. */
async function stubGrowingList(
  page: Page,
  readMarker: (read: number) => string = (read) => `{"moved":${read}}`,
): Promise<GrowingList> {
  let newestId = SHOWN_ENTRIES;
  let markerReads = 0;
  const buildEntries = () =>
    Array.from({ length: newestId }, (_, index) => {
      const id = newestId - index;
      return entryWire({ id, title: titleOf(id), source: FEED_TITLE });
    });

  await stubOneFeedReader(page, FEED_TITLE);
  await stubEntryStates(page, buildEntries());
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const entries = buildEntries();
      await route.fulfill({
        json: {
          entries: entries.slice(0, PAGE_SIZE),
          nextCursor: entries.length > PAGE_SIZE ? 'next' : null,
        },
      });
    },
  );
  await page.route('**/shared/change-marker.json**', (route) =>
    route.fulfill({ contentType: 'application/json', body: readMarker(++markerReads) }),
  );

  return {
    arrive: (count) => {
      newestId += count;
    },
  };
}

async function openList(page: Page): Promise<void> {
  const markerRead = page.waitForResponse('**/shared/change-marker.json**');
  await page.goto('/');
  await expect(row(page, SHOWN_ENTRIES)).toBeVisible();
  await markerRead;
}

const row = (page: Page, id: number) =>
  page.locator('.rows').getByText(titleOf(id), { exact: true });
const strip = (page: Page) => page.locator('.new-posts');
const pill = (page: Page) => strip(page).locator('app-new-posts-pill [role="status"]');
const showButton = (page: Page, name: string) =>
  pill(page).getByRole('button', { name, exact: true });
const tick = (page: Page) => page.clock.runFor(POLL_TICK_MS);

test.beforeEach(({ page }) => page.clock.install());

test('offers the posts that arrived and shows them from the top', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);
  await scrollPageTo(page, 600);

  list.arrive(2);
  await tick(page);

  await expect(showButton(page, '2 new posts')).toBeVisible();
  await expect(row(page, 32)).toHaveCount(0);
  expect(await pageScrollY(page)).toBe(600);

  await showButton(page, '2 new posts').click();

  await expect(row(page, 32)).toBeInViewport();
  await expect(pill(page)).toHaveCount(0);
  await expect.poll(() => pageScrollY(page)).toBe(0);
});

test('closes without touching the list, and returns when more arrive', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);

  list.arrive(1);
  await tick(page);
  await expect(showButton(page, '1 new post')).toBeVisible();

  await pill(page).getByRole('button', { name: 'Dismiss' }).click();
  await expect(pill(page)).toHaveCount(0);
  await expect(row(page, 31)).toHaveCount(0);

  list.arrive(2);
  await tick(page);
  await expect(showButton(page, '3 new posts')).toBeVisible();
});

test('offers posts the list cache was late with', async ({ page }) => {
  const list = await stubGrowingList(page, (read) => (read === 1 ? 'before' : 'imported'));
  await openList(page);

  const oldPage = page.waitForResponse((response) => response.url().includes('/api/entries?'));
  await tick(page);
  await oldPage;
  await page.clock.runFor(1_000);
  await nextFrames(page);
  await expect(pill(page)).toHaveCount(0);

  list.arrive(2);
  for (let ticks = 0; ticks < 4; ticks++) await tick(page);

  await expect(showButton(page, '2 new posts')).toBeVisible();
});

test('stands in the list column under its header', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const list = await stubGrowingList(page);
  await openList(page);
  list.arrive(2);
  await tick(page);
  await expect(pill(page)).toBeVisible();
  await settleAnimations(strip(page));

  const box = await boxOf(pill(page));
  const column = await boxOf(page.locator('.list-frame.lead'));
  const header = await boxOf(page.locator('.list-frame.lead .list-header'));
  const pillCentre = box.x + box.width / 2;
  const columnCentre = column.x + column.width / 2;
  expect(Math.abs(pillCentre - columnCentre)).toBeLessThanOrEqual(1);
  expect(Math.abs(box.y - (header.y + header.height + SPACE_3))).toBeLessThanOrEqual(1);
});

test('fits a narrow phone', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 700 });
  const list = await stubGrowingList(page);
  await openList(page);

  list.arrive(PAGE_SIZE);
  await tick(page);

  await expect(showButton(page, '100+ new posts')).toBeVisible();
  expect((await boxOf(pill(page))).x).toBeGreaterThanOrEqual(16);
  expect(await rightEdge(pill(page))).toBeLessThanOrEqual(304);
});
