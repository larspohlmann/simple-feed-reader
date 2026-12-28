import { test, expect, Page } from '@playwright/test';
import type { SubscriptionDto } from '../src/app/reader/models';
import { setVisibility } from '../src/testing/visibility-testing';
import { nextFrames, settleAnimations } from './support/animations';
import { boxOf, rightEdge } from './support/geometry';
import { stubImageHost } from './support/images';
import {
  countsJson,
  entryWire,
  oneFeedJson,
  stubEntryStates,
  stubMovingChangeMarker,
  stubOneFeedReader,
} from './support/reader';
import { pageScrollY, scrollPageTo } from './support/scroll';

/** An open list offers the posts that arrived since it loaded, and loads them only when asked (#3295). */

const FEED_TITLE = 'New posts fixture feed';
const SHOWN_ENTRIES = 30;
const PAGE_SIZE = 100;
const POLL_TICK_MS = 31_000;
const CACHE_CATCH_UP_MS = 90_000;
const SPACE_3 = 12;

const titleOf = (id: number) => `New posts fixture ${id}`;
const imageOf = (id: number) => `https://images.test/${id}.png`;

interface GrowingList {
  /** Puts this many newer posts on top of the server's list, and counts them. */
  arrive(count: number): void;
  /** Counts this many newer posts; the list's page stays old until `catchUp()`. */
  arriveAheadOfPage(count: number): void;
  catchUp(): void;
}

interface ListOverrides {
  readonly feed?: Partial<SubscriptionDto>;
  /** The post that leads the list whatever arrives, as in one that goes by publish time. */
  readonly publishedLast?: number;
}

/** A list on the server that grows, beside a change marker that moves on every read, so that each tick asks the counts. */
async function stubGrowingList(
  page: Page,
  { feed = {}, publishedLast }: ListOverrides = {},
): Promise<GrowingList> {
  let arrivedId = SHOWN_ENTRIES;
  let newestId = SHOWN_ENTRIES;
  const listIds = () => {
    const newestFirst = Array.from({ length: newestId }, (_, index) => newestId - index);
    if (publishedLast === undefined) return newestFirst;
    return [publishedLast, ...newestFirst.filter((id) => id !== publishedLast)];
  };
  const buildEntries = () =>
    listIds().map((id) => {
      const imageUrl = id > SHOWN_ENTRIES ? imageOf(id) : null;
      return entryWire({ id, title: titleOf(id), source: FEED_TITLE, imageUrl });
    });

  // A feed at its cap: every arrival pushes an old post out, so its count stands (#3297).
  const buildSubscriptions = () =>
    oneFeedJson(FEED_TITLE, { entryCount: SHOWN_ENTRIES, newestEntryId: arrivedId, ...feed });

  await stubOneFeedReader(page, FEED_TITLE);
  await page.route(
    (url) => url.pathname === '/api/subscriptions',
    (route) => route.fulfill({ json: buildSubscriptions() }),
  );
  await page.route(
    (url) => url.pathname === '/api/subscriptions/counts',
    (route) => route.fulfill({ json: countsJson(buildSubscriptions()) }),
  );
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
  await stubImageHost(page, 'images.test');
  await stubMovingChangeMarker(page);

  const catchUp = () => {
    newestId = arrivedId;
  };
  const arriveAheadOfPage = (count: number) => {
    arrivedId += count;
  };
  return {
    arrive: (count) => {
      arriveAheadOfPage(count);
      catchUp();
    },
    arriveAheadOfPage,
    catchUp,
  };
}

async function openList(page: Page, url = '/'): Promise<void> {
  const markerRead = page.waitForResponse('**/shared/change-marker.json**');
  const countsLoaded = page.waitForResponse('**/api/subscriptions');
  await page.goto(url);
  await expect(row(page, SHOWN_ENTRIES)).toBeVisible();
  await markerRead;
  await countsLoaded;
}

/** Runs one poll tick and waits until the counts it asked for are in. */
async function tickCounts(page: Page): Promise<void> {
  const counts = page.waitForResponse('**/api/subscriptions/counts');
  await tick(page);
  await counts;
  await page.clock.runFor(1_000);
  await nextFrames(page);
}

const row = (page: Page, id: number) =>
  page.locator('.rows').getByText(titleOf(id), { exact: true });
const strip = (page: Page) => page.locator('.new-posts');
const pill = (page: Page) => strip(page).locator('app-new-posts-pill [role="status"]');
const showButton = (page: Page, name: string) =>
  pill(page).getByRole('button', { name, exact: true });
const divider = (page: Page) => page.locator('app-list-divider');
const setTabVisibility = (page: Page, state: DocumentVisibilityState) =>
  page.evaluate(setVisibility, state);
const tick = (page: Page) => page.clock.runFor(POLL_TICK_MS);

async function expectDividerBetween(page: Page, newId: number, earlierId: number): Promise<void> {
  await expect(divider(page)).toHaveText('Earlier posts');
  const { y } = await boxOf(divider(page));
  expect(y).toBeGreaterThan((await boxOf(row(page, newId))).y);
  expect(y).toBeLessThan((await boxOf(row(page, earlierId))).y);
}

/** How many times the browser has asked for the list since the call. */
function countPageReads(page: Page): () => number {
  let reads = 0;
  page.on('request', (request) => {
    if (request.method() === 'GET' && new URL(request.url()).pathname === '/api/entries') reads++;
  });
  return () => reads;
}

async function openFromSidebar(page: Page, name: RegExp): Promise<void> {
  const loaded = page.waitForResponse((response) => response.url().includes('/api/entries?'));
  await page.locator('app-sidebar').getByRole('link', { name }).click();
  await loaded;
}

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

  const pageReads = countPageReads(page);
  await showButton(page, '2 new posts').click();

  await expect(row(page, 32)).toBeInViewport();
  await expectDividerBetween(page, 31, 30);
  expect(pageReads()).toBe(0);
  await expect(pill(page)).toHaveCount(0);
  await expect.poll(() => pageScrollY(page)).toBe(0);
});

test('scrolls up to the posts instead of jumping (#3328)', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);
  await scrollPageTo(page, 1500);
  list.arrive(2);
  await tick(page);
  await expect(showButton(page, '2 new posts')).toBeVisible();

  await page.evaluate((newestTitle) => {
    const seen: { top: number; shown: boolean }[] = [];
    Object.assign(window, { seen });
    addEventListener('scroll', () => {
      const shown = document.querySelector('.rows')!.textContent.includes(newestTitle);
      seen.push({ top: scrollY, shown });
    });
  }, titleOf(32));
  await showButton(page, '2 new posts').click();
  await expect(row(page, 32)).toBeInViewport();
  await expect.poll(() => pageScrollY(page)).toBe(0);

  const seen = await page.evaluate(
    () => (window as unknown as { seen: { top: number; shown: boolean }[] }).seen,
  );
  const onTheWay = seen.filter(({ top }) => top > 0 && top < 1500);
  expect(onTheWay.length).toBeGreaterThan(3);
  expect(onTheWay.filter(({ shown }) => shown)).toEqual([]);
});

test('has the pictures of the new posts before they are asked for (#3328)', async ({ page }) => {
  const list = await stubGrowingList(page);
  const requested: string[] = [];
  page.on('request', (request) => {
    if (request.url().startsWith('https://images.test/')) requested.push(request.url());
  });
  await openList(page);

  list.arrive(2);
  await tick(page);
  await expect(showButton(page, '2 new posts')).toBeVisible();
  await expect.poll(() => new Set(requested)).toEqual(new Set([31, 32].map(imageOf)));
  await expect(row(page, 32)).toHaveCount(0);
});

test("puts the new posts of a network's list above one published after them (#3334)", async ({
  page,
}) => {
  const social = { network: 'bluesky', kind: 'home', accountId: 4 } as const;
  const list = await stubGrowingList(page, { feed: { social }, publishedLast: SHOWN_ENTRIES });
  await openList(page, '/?network=bluesky');
  list.arrive(2);
  await tick(page);

  await showButton(page, '2 new posts').click();

  await expectDividerBetween(page, 31, SHOWN_ENTRIES);
});

test('shows a full page of new posts without a request (#3328)', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);
  await scrollPageTo(page, 600);
  list.arrive(PAGE_SIZE);
  await tick(page);
  await expect(showButton(page, '100+ new posts')).toBeVisible();

  const pageReads = countPageReads(page);
  await showButton(page, '100+ new posts').click();

  await expect(row(page, SHOWN_ENTRIES + PAGE_SIZE)).toBeInViewport();
  await expect(row(page, SHOWN_ENTRIES)).toHaveCount(0);
  await expect(divider(page)).toHaveCount(0);
  expect(pageReads()).toBe(0);
  await expect.poll(() => pageScrollY(page)).toBe(0);
});

test('closes for as long as the list is open', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);
  const pageReads = countPageReads(page);

  list.arrive(1);
  await tickCounts(page);
  await expect(showButton(page, '1 new post')).toBeVisible();
  expect(pageReads()).toBe(1);

  await pill(page).getByRole('button', { name: 'Dismiss' }).click();
  await expect(pill(page)).toHaveCount(0);

  list.arrive(2);
  await tickCounts(page);
  await expect(pill(page)).toHaveCount(0);
  await expect(row(page, 33)).toHaveCount(0);
  expect(pageReads()).toBe(1);

  await openFromSidebar(page, /^Favorites/);
  await openFromSidebar(page, /^All items/);
  await expect(row(page, 33)).toBeVisible();

  list.arrive(1);
  await tickCounts(page);
  await expect(showButton(page, '1 new post')).toBeVisible();
});

test('reads nothing while no post arrives in the list', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);
  const pageReads = countPageReads(page);

  await tickCounts(page);
  await tickCounts(page);
  expect(pageReads()).toBe(0);

  list.arrive(1);
  await tickCounts(page);
  await expect(showButton(page, '1 new post')).toBeVisible();
  expect(pageReads()).toBe(1);
});

test('offers posts the list cache was late with', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);

  list.arriveAheadOfPage(2);
  const oldPage = page.waitForResponse((response) => response.url().includes('/api/entries?'));
  await tickCounts(page);
  await oldPage;
  await nextFrames(page);
  await expect(pill(page)).toHaveCount(0);

  list.catchUp();
  await page.clock.runFor(CACHE_CATCH_UP_MS);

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

test('dots the icon of a hidden tab until the posts are loaded (#3299)', async ({ page }) => {
  const list = await stubGrowingList(page);
  await openList(page);
  const icon = page.locator('link[rel="icon"][type="image/svg+xml"]');
  await expect(icon).toHaveAttribute('href', /^favicon\.svg/);

  await setTabVisibility(page, 'hidden');
  list.arrive(2);
  await tick(page);
  await expect(icon).toHaveAttribute('href', /^favicon-new-posts\.svg/);
  expect((await page.request.get('/favicon-new-posts.svg')).ok()).toBe(true);
  expect((await page.request.get('/favicon-new-posts-32.png')).ok()).toBe(true);

  await setTabVisibility(page, 'visible');
  await showButton(page, '2 new posts').click();
  await expect(icon).toHaveAttribute('href', /^favicon\.svg/);
});
