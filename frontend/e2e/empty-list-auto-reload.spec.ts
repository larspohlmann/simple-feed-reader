import { test, expect, Page } from '@playwright/test';
import { entryWire, oneFeedJson, stubOneFeedReader } from './support/reader';

const FEED_TITLE = 'Auto reload fixture feed';
const FIRST_TITLE = 'Auto reload fixture first';
const SECOND_TITLE = 'Auto reload fixture second';
const SIDEBAR_POLL_TICK_MS = 30_000;

const ENTRIES = [
  entryWire({ id: 1, title: FIRST_TITLE, source: FEED_TITLE }),
  entryWire({ id: 2, title: SECOND_TITLE, source: FEED_TITLE }),
];

async function stubFillingFeed(page: Page): Promise<{ fill: () => void }> {
  let filled = false;
  let markerReads = 0;

  await stubOneFeedReader(page, FEED_TITLE);
  await page.route(/\/api\/subscriptions(?:[?#]|$)/, (route) =>
    route.fulfill({ json: oneFeedJson(FEED_TITLE, { unreadCount: 0 }) }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      await route.fulfill({ json: { entries: filled ? ENTRIES : [], nextCursor: null } });
    },
  );
  await page.route('**/api/subscriptions/counts**', async (route) => {
    const { subscriptions, ...totals } = oneFeedJson(FEED_TITLE, {
      unreadCount: filled ? ENTRIES.length : 0,
    });
    await route.fulfill({
      json: {
        ...totals,
        subscriptions: subscriptions.map(({ id, unreadCount, entryCount }) => ({
          id,
          unreadCount,
          entryCount,
        })),
      },
    });
  });
  await page.route('**/state/change-marker.json**', (route) =>
    route.fulfill({ contentType: 'application/json', body: `{"moved":${++markerReads}}` }),
  );

  return {
    fill: () => {
      filled = true;
    },
  };
}

test('an empty unread list fills itself when the unread count rises', async ({ page }) => {
  // The unread-only switch is per-device localStorage in a fresh context, so there is nothing to restore.
  await page.clock.install();
  const feed = await stubFillingFeed(page);
  await page.goto('/');

  await page.getByRole('switch', { name: 'only unread' }).click();
  await expect(page.getByText("You're all caught up.")).toBeVisible();

  feed.fill();
  await page.clock.runFor(SIDEBAR_POLL_TICK_MS + 1_000);

  await expect(page.getByText(FIRST_TITLE)).toBeVisible();
  await expect(page.getByText(SECOND_TITLE)).toBeVisible();
});
