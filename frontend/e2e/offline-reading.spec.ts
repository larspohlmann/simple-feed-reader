import { test, expect, Locator, Page } from '@playwright/test';
import type { EntryDto } from '../src/app/reader/models';
import { presetLocalStorage } from './support/auth';
import { ONE_PIXEL_PNG, stubFixtureImages } from './support/images';
import {
  entryDetailJson,
  entryWire,
  oneFeedJson,
  readerFailedJson,
  stubEntryStates,
  stubOneFeedReader,
} from './support/reader';

const IMAGE_URL = 'https://fixtures.invalid/kept-photo.jpg';
const LABEL = { id: 7, name: 'Weekend', color: null, icon: null };
const LABELLED_TEXT = 'The kept article, read from the device.';

const LABELLED = entryWire({ id: 1, title: 'Labelled kept entry', labels: [LABEL], isKept: true });
const PLAIN = entryWire({ id: 2, title: 'Plain kept entry', isKept: true });
const KEPT = [LABELLED, PLAIN];
const ALL = [3, 4, 5].map((id) => entryWire({ id, title: `Unkept entry ${id}` }));

const BODIES = new Map<number, string>([
  [LABELLED.id, `<p>${LABELLED_TEXT}</p><p><img src="${IMAGE_URL}" alt="kept"></p>`],
  [PLAIN.id, '<p>A body without a picture.</p>'],
]);

const pill = (page: Page) => page.locator('app-offline-pill .pill');
const offlineEmptyState = (page: Page) => page.getByText("This list isn't available offline.");

/** Ten seconds short of the minute offline mode waits for, then past it. */
async function waitOutTheMinute(page: Page, hiddenUntilThen: Locator[] = []): Promise<void> {
  await page.clock.fastForward('00:50');
  for (const locator of [pill(page), ...hiddenUntilThen]) await expect(locator).toBeHidden();
  await page.clock.fastForward('00:11');
  await expect(pill(page)).toBeVisible();
}

/**
 * The connection the spec controls. `setOffline` alone is no dropout: routed requests are still fulfilled
 * under it, so the probe would succeed against its stub. `failRequests()` aborts every `/api` request
 * instead; `disconnect()` adds `setOffline` for the browser's `offline` event, which also blocks the dev
 * server, so a page that has yet to load only fails its requests.
 */
interface Connection {
  failRequests(): void;
  disconnect(): Promise<void>;
}

/** The stubbed server in Automatic, the mode that syncs and switches on its own. */
async function stubReader(page: Page): Promise<Connection> {
  await presetLocalStorage(page, { 'sfr.user.1.offlineMode': 'automatic' });
  return stubServer(page);
}

/** Everything the reader and the offline sync ask for, owned by the spec. */
async function stubServer(page: Page): Promise<Connection> {
  await stubOneFeedReader(page, 'Fixture feed');
  await stubFixtureImages(page);
  await stubEntryStates(page, [...KEPT, ...ALL]);
  await presetLocalStorage(page, { 'sfr.user.1.offlineImages': 'on' });
  await page.route('**/api/health', (route) => route.fulfill({ json: { status: 'ok' } }));
  await page.route(/\/api\/subscriptions(?:[?#]|$)/, (route) =>
    route.fulfill({ json: { ...oneFeedJson('Fixture feed'), keptCount: 2, favoritesCount: 1 } }),
  );
  await page.route('**/api/entries/mark-read-batch', (route) => route.fulfill({ status: 204 }));
  await page.route('**/api/entries/*/reader', (route) =>
    route.fulfill({ json: readerFailedJson('unextractable') }),
  );
  await page.route(
    (url) => /^\/api\/entries\/\d+$/.test(url.pathname),
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const id = Number(new URL(route.request().url()).pathname.split('/').pop());
      const entry = [...KEPT, ...ALL].find((candidate) => candidate.id === id);
      if (entry === undefined) return route.fulfill({ status: 404 });
      await route.fulfill({ json: entryDetailJson(entry, BODIES.get(id) ?? '<p>Body.</p>') });
    },
  );
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const view = new URL(route.request().url()).searchParams.get('view');
      const entries: EntryDto[] = view === 'kept' ? KEPT : ALL;
      await route.fulfill({ json: { entries, nextCursor: null } });
    },
  );
  await page.route(
    (url) => url.pathname === '/api/image-proxy',
    (route) => route.fulfill({ contentType: 'image/png', body: ONE_PIXEL_PNG }),
  );

  let connected = true;
  // Registered last so it answers first: once dropped, no stub above is reached.
  await page.route('**/api/**', (route) =>
    connected ? route.fallback() : route.abort('internetdisconnected'),
  );
  const failRequests = (): void => {
    connected = false;
  };
  return {
    failRequests,
    disconnect: async () => {
      failRequests();
      await page.context().setOffline(true);
    },
  };
}

/** What the offline library holds once a sync pass has stored it. */
async function countStored(page: Page): Promise<{ items: number; images: number }> {
  return page.evaluate(
    () =>
      new Promise((resolve) => {
        const request = indexedDB.open('sfr-offline');
        request.onsuccess = () => {
          const database = request.result;
          const transaction = database.transaction(['items', 'images'], 'readonly');
          const items = transaction.objectStore('items').count();
          const images = transaction.objectStore('images').count();
          transaction.oncomplete = () => {
            database.close();
            resolve({ items: items.result, images: images.result });
          };
        };
        request.onerror = () => resolve({ items: 0, images: 0 });
      }),
  );
}

test.beforeEach(async ({ page }) => {
  await page.clock.install();
});

test('reads a kept article offline', async ({ page }) => {
  const connection = await stubReader(page);
  await page.goto('/?view=kept');
  await expect(page.getByText(LABELLED.title).first()).toBeVisible();
  await expect.poll(() => countStored(page), { timeout: 15_000 }).toEqual({ items: 2, images: 1 });

  await connection.disconnect();
  await waitOutTheMinute(page);

  const favorites = page.locator('app-sidebar-collection[collection="favorites"]').first();
  await expect(favorites).toHaveAttribute('inert', '');
  await expect(favorites.locator('.folder-head')).toHaveCSS('opacity', '0.35');
  const allItems = page.locator('app-sidebar-views[section="all-items"]').first();
  await expect(allItems.locator('.folder-head')).toHaveCSS('opacity', '0.35');
  const kept = page.locator('app-sidebar-collection[collection="kept"]').first();
  await expect(kept.locator('.folder-head')).toHaveCSS('opacity', '1');
  await favorites.getByRole('link').click({ force: true });
  await expect(page).toHaveURL(/view=kept/);

  await page.getByText(LABELLED.title).first().click();
  const article = page.locator('app-reader-view');
  await expect(article.getByText(LABELLED_TEXT)).toBeVisible();
  await expect(article.locator('img[alt="kept"]')).toHaveAttribute('src', /^blob:/);
});

test('keeps the list on screen when the connection drops', async ({ page }) => {
  const connection = await stubReader(page);
  await page.goto('/?view=all');
  for (const entry of ALL) await expect(page.getByText(entry.title).first()).toBeVisible();

  await connection.disconnect();
  await waitOutTheMinute(page);

  await expect(page).toHaveURL(/\/\?view=all$/);
  for (const entry of ALL) await expect(page.getByText(entry.title).first()).toBeVisible();
  await expect(offlineEmptyState(page)).toBeHidden();
});

test('starts offline on another view without moving', async ({ page }) => {
  const connection = await stubReader(page);
  connection.failRequests();
  await page.goto('/?view=all');
  await expect(
    page.getByRole('button', { name: 'Switch to offline mode', exact: true }),
  ).toBeVisible();

  await waitOutTheMinute(page, [offlineEmptyState(page)]);

  await expect(offlineEmptyState(page)).toBeVisible();
  await expect(page).toHaveURL(/\/\?view=all$/);
});

test('offers offline mode when a request fails', async ({ page }) => {
  await stubReader(page);
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.abort('internetdisconnected'),
  );
  await page.goto('/?view=all');
  const switchToOffline = page.getByRole('button', { name: 'Switch to offline mode', exact: true });
  await expect(switchToOffline).toBeVisible();
  await expect(pill(page)).toBeHidden();

  await switchToOffline.click();

  await expect(pill(page)).toBeVisible({ timeout: 1_000 });
});

test('the failure banner keeps its message readable on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await stubReader(page);
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.abort('internetdisconnected'),
  );
  await page.goto('/?view=all');
  const banner = page.locator('app-error-banner .banner');
  await expect(banner.getByRole('button', { name: 'Switch to offline mode' })).toBeVisible();

  const bannerBox = await banner.boundingBox();
  const textBox = await banner.locator('.text').boundingBox();
  expect(textBox!.width).toBeGreaterThan(bannerBox!.width / 2);
});

test('switching to offline mode from the failure banner leaves no banner behind', async ({
  page,
}) => {
  await stubReader(page);
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.abort('internetdisconnected'),
  );
  await page.goto('/?view=all');
  const banner = page.locator('app-error-banner');
  await banner.getByRole('button', { name: 'Switch to offline mode' }).click();

  await expect(pill(page)).toBeVisible();
  await expect(banner).toHaveCount(0);
});

test('starts offline on Kept with the stored items', async ({ page }) => {
  const connection = await stubReader(page);
  await page.goto('/?view=kept');
  await expect(page.getByText(LABELLED.title).first()).toBeVisible();
  await expect.poll(() => countStored(page), { timeout: 15_000 }).toEqual({ items: 2, images: 1 });

  connection.failRequests();
  await page.reload();

  for (const entry of KEPT) await expect(page.getByText(entry.title).first()).toBeVisible();
  await expect(pill(page)).toBeHidden();
  await expect(page).toHaveURL(/\/\?view=kept$/);
});

test('switching to on in settings, then back, shows the kept list offline', async ({ page }) => {
  await stubReader(page);
  await page.goto('/?view=kept');
  await expect(page.getByText(LABELLED.title).first()).toBeVisible();
  await expect.poll(() => countStored(page), { timeout: 15_000 }).toEqual({ items: 2, images: 1 });
  await page.goto('/?view=all');
  await expect(page.getByText(ALL[0].title).first()).toBeVisible();

  await page.goto('/settings/offline');
  const offlineMode = page.getByRole('group', { name: 'Offline mode', exact: true });
  await offlineMode.getByRole('button', { name: 'On', exact: true }).click();
  const healthRequests: string[] = [];
  page.on('request', (request) => {
    if (new URL(request.url()).pathname === '/api/health') healthRequests.push(request.url());
  });
  await page.locator('a.back').click();

  await expect(page).toHaveURL(/\/\?view=kept$/);
  for (const entry of KEPT) await expect(page.getByText(entry.title).first()).toBeVisible();
  await expect(pill(page)).toBeVisible();
  await page.clock.fastForward('02:00');
  await page.evaluate(() => undefined);
  expect(healthRequests).toEqual([]);
});

test('stores the kept list by hand in the default mode', async ({ page }) => {
  await stubServer(page);
  await page.goto('/settings/offline');
  const syncNow = page.getByRole('button', { name: 'Sync now', exact: true });
  await expect(syncNow).toBeEnabled();
  await page.clock.fastForward('00:05');
  expect(await countStored(page)).toEqual({ items: 0, images: 0 });

  await syncNow.click();

  await expect.poll(() => countStored(page), { timeout: 15_000 }).toEqual({ items: 2, images: 1 });
});

test('the pill leaves on mode when the server answers', async ({ page }) => {
  await stubReader(page);
  await presetLocalStorage(page, { 'sfr.user.1.offlineMode': 'on' });
  await page.goto('/?view=kept');
  await expect(pill(page)).toBeVisible();

  await pill(page).click();
  await page.getByRole('button', { name: 'Go online', exact: true }).click();

  await expect(pill(page)).toBeHidden();
  expect(await page.evaluate(() => localStorage.getItem('sfr.user.1.offlineMode'))).toBe(
    'automatic',
  );
});

test('a shorter threshold switches sooner', async ({ page }) => {
  const connection = await stubReader(page);
  await presetLocalStorage(page, { 'sfr.user.1.offlineAfter': '15' });
  await page.goto('/?view=all');
  for (const entry of ALL) await expect(page.getByText(entry.title).first()).toBeVisible();

  await connection.disconnect();
  await page.clock.fastForward('00:10');
  await expect(pill(page)).toBeHidden();
  await page.clock.fastForward('00:06');

  await expect(pill(page)).toBeVisible();
});
