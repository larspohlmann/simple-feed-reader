import { test, expect, Page } from '@playwright/test';
import { signInAsAdmin } from './support/auth';
import { entryWire, oneFeedJson } from './support/reader';
import { nextFrames } from './support/animations';
import { pageScrollY } from './support/scroll';
import { makeTag } from '../src/app/reader/testing/tag.factory';

/** How far down the list the spec scrolls before switching lists. */
const SCROLLED_TO = 900;

const TAG = makeTag(7001, 'Scroll fixture', { position: 0 });

/** The two lists under test, each named by the sidebar link that opens it and by
 *  a row title only that list holds — the switch is only complete once the
 *  incoming list's own rows are on screen, and identical fixtures could not say. */
const ALL_LIST = { link: 'All items', rowPrefix: 'All fixture entry' };
const TAG_LIST = { link: TAG.name, rowPrefix: 'Tag fixture entry' };

/** The results a search shows, named apart from both lists for the same reason:
 *  only their own rows prove the search — and not the list under it — is up. */
const SEARCH_RESULTS = { rowPrefix: 'Search fixture entry' };

/** A term long enough for the field to search on (MIN_SEARCH_LENGTH). */
const SEARCH_TERM = 'fixture';

/** The phone the header's own search bar is built for. */
const PHONE = { width: 375, height: 667 };

/** Where the list rests when the search is opened. The header retracts on the
 *  way down and comes back on the way up, so the search button is only in reach
 *  after a scroll back — which is how a thumb reaches it too. */
const RESTS_AT = SCROLLED_TO - 200;

function entry(id: number, title: string) {
  return entryWire({ id, title, subscriptionId: 7002, source: 'Scroll fixture feed' });
}

/** Long enough that both lists scroll well past SCROLLED_TO. */
function entriesFor(list: { rowPrefix: string }) {
  return Array.from({ length: 60 }, (_, index) =>
    entry(index + 1, `${list.rowPrefix} ${index + 1}`),
  );
}

const SUBSCRIPTIONS = oneFeedJson('Scroll fixture feed', {
  id: 7002,
  feedId: 7003,
  tags: [TAG],
  unreadCount: 60,
});

async function stubGet(page: Page, pathname: string, json: unknown): Promise<void> {
  await page.route(
    (url) => url.pathname === pathname,
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      await route.fulfill({ status: 200, json });
    },
  );
}

/**
 * Own every list this spec scrolls. The assertion is about a scroll offset, so
 * both lists must be reliably taller than the viewport — reading whatever the
 * seeded account happens to hold would pass on a developer machine and fail on a
 * fresh database.
 *
 * Matched on the pathname so `/api/entries/{id}` and `/api/entries/{id}/state`
 * still reach the real backend.
 */
async function stubReaderData(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const url = new URL(route.request().url());
      const list = url.searchParams.get('tag') === String(TAG.id) ? TAG_LIST : ALL_LIST;
      await route.fulfill({ status: 200, json: { entries: entriesFor(list), nextCursor: null } });
    },
  );
  await stubGet(page, '/api/entries/search', {
    entries: entriesFor(SEARCH_RESULTS),
    nextCursor: null,
  });
  await stubGet(page, '/api/subscriptions', SUBSCRIPTIONS);
  await stubGet(page, '/api/tags', { tags: [TAG] });
}

async function signInWithReaderData(page: Page): Promise<boolean> {
  await stubReaderData(page);
  return signInAsAdmin(page);
}

/**
 * Wait for a list's own rows before touching the scroller. The outgoing list
 * stays rendered while the next query runs (#254), so the scroller is visible
 * throughout a switch — and an offset scrolled before the incoming rows land is
 * never written to that list's memory, which would leave every assertion below
 * passing against an empty memory.
 */
async function showsRowsOf(page: Page, list: { rowPrefix: string }): Promise<void> {
  await expect(page.getByText(`${list.rowPrefix} 1`, { exact: true })).toBeVisible();
}

async function openList(page: Page, list: { link: string; rowPrefix: string }): Promise<void> {
  await page
    .getByRole('navigation', { name: 'Feeds' })
    .getByRole('link', { name: list.link })
    .click();
  await showsRowsOf(page, list);
}

/** On a phone the sidebar is a drawer, so a list is opened through it. */
async function openTagListFromDrawer(page: Page): Promise<void> {
  await page.getByRole('button', { name: 'Toggle sidebar' }).click();
  await openList(page, TAG_LIST);
}

async function scrollListTo(page: Page, top: number): Promise<void> {
  // Block until the scroll EVENT this scroll produces has been dispatched and
  // handled, not merely until scrollTop settles. `scrollTo` sets scrollTop
  // synchronously, so polling the offset can pass before the list's own scroll
  // handler runs — and two such scrolls in a row then coalesce into one event
  // the header reads as a single downward move, leaving it hidden for good
  // (#830). Awaiting the event keeps each direction change its own gesture.
  await page.evaluate(
    (to) =>
      new Promise<void>((resolve) => {
        if (window.scrollY === to) return resolve();
        window.addEventListener('scroll', () => resolve(), { once: true });
        window.scrollTo({ top: to });
      }),
    top,
  );
  await expect.poll(() => pageScrollY(page)).toBe(top);
}

/**
 * Asking for a list is not the same as returning to one (#286). A click on a tag
 * or on "All items" asks for that list and must show it from the top; back and
 * forward return to a list, where the remembered place is the point.
 */
test.describe('list scroll position on a list switch', () => {
  test('a clicked list starts at the top, and going back restores the place left behind', async ({
    page,
  }) => {
    const signedIn = await signInWithReaderData(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    // Give BOTH lists a remembered place, so neither assertion below can pass
    // merely because that list had never been scrolled.
    await showsRowsOf(page, ALL_LIST);
    await scrollListTo(page, SCROLLED_TO);
    await openList(page, TAG_LIST);
    await scrollListTo(page, SCROLLED_TO);

    // --- Back restores the place the list was left at. ---
    await page.goBack();
    await showsRowsOf(page, ALL_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(SCROLLED_TO);

    // --- A click asks for the list afresh: top, not where it was left. ---
    await openList(page, TAG_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(0);
  });

  /**
   * Settings destroys the reader shell. The rule has to survive that: a listener
   * tied to the shell's lifetime would come back knowing nothing about the list
   * the user had left, and the next click would restore instead of reset.
   */
  test('a click still starts at the top after a trip through settings', async ({ page }) => {
    const signedIn = await signInWithReaderData(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    // Give BOTH lists a remembered place, so the reset below cannot pass merely
    // because the list it clicks had never been scrolled.
    await showsRowsOf(page, ALL_LIST);
    await scrollListTo(page, SCROLLED_TO);
    await openList(page, TAG_LIST);
    await scrollListTo(page, SCROLLED_TO);

    await page.getByRole('button', { name: 'Account' }).click();
    await page.getByRole('menuitem', { name: 'Settings' }).click();
    await expect(page).toHaveURL(/\/settings/);

    // "Reader" returns to the list the user left, not to All items (#969).
    await page.getByRole('link', { name: 'Reader', exact: true }).click();
    await showsRowsOf(page, TAG_LIST);

    // Clicking the other remembered list proves the reset survived the teardown:
    // it lands at the top, not where it was left.
    await openList(page, ALL_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(0);
  });

  test('a reload lands where the list was left, as a resume-reload must', async ({ page }) => {
    const signedIn = await signInWithReaderData(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    await showsRowsOf(page, ALL_LIST);
    await scrollListTo(page, SCROLLED_TO);

    await page.reload();

    await showsRowsOf(page, ALL_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(SCROLLED_TO);
  });
});

/**
 * The unread filter lives in localStorage, not the URL (#1126), so the list on
 * screen — and the place it remembers — is the URL's list with the filter
 * applied. Flipping the filter asks for a different list, so it starts at the top.
 */
test.describe('list scroll position with the unread filter on', () => {
  function unreadSwitch(page: Page) {
    return page.getByRole('switch', { name: 'only unread' });
  }

  /** Turns the filter on through the UI after signing in, and waits for the unread list to land:
   *  its rows match the old ones, and landing starts it at the top, undoing an earlier scroll. */
  async function turnUnreadOn(page: Page): Promise<void> {
    await showsRowsOf(page, ALL_LIST);
    const unreadList = page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === '/api/entries' &&
        new URL(response.url()).searchParams.get('view') === 'unread',
    );
    await unreadSwitch(page).click();
    await expect(unreadSwitch(page)).toHaveAttribute('aria-checked', 'true');
    await unreadList;
    await nextFrames(page);
  }

  test('a clicked list starts at the top', async ({ page }) => {
    const signedIn = await signInWithReaderData(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    await turnUnreadOn(page);
    await scrollListTo(page, SCROLLED_TO);
    await openList(page, TAG_LIST);

    await openList(page, ALL_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(0);
  });

  test('flipping the filter starts the list at the top', async ({ page }) => {
    const signedIn = await signInWithReaderData(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    // Give the unread list a remembered place, so flipping back to it cannot
    // land at the top merely because it had never been scrolled.
    await turnUnreadOn(page);
    await scrollListTo(page, SCROLLED_TO);
    await unreadSwitch(page).click();
    await expect(unreadSwitch(page)).toHaveAttribute('aria-checked', 'false');
    await expect.poll(() => pageScrollY(page)).toBe(0);

    await unreadSwitch(page).click();
    await expect(unreadSwitch(page)).toHaveAttribute('aria-checked', 'true');
    await showsRowsOf(page, ALL_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(0);
  });
});

/**
 * A search is a list the user asks for by typing, and closing it is a return to
 * the list it was started from — not a click on a new one (#579). On a phone the
 * search bar covers the header, so this is where the loss was seen.
 */
test.describe('list scroll position around a search', () => {
  test.use({ viewport: PHONE, isMobile: true, hasTouch: true });

  test('closing the search lands back where the list was left', async ({ page }) => {
    const signedIn = await signInWithReaderData(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    await showsRowsOf(page, ALL_LIST);
    await openTagListFromDrawer(page);
    await scrollListTo(page, SCROLLED_TO);
    await scrollListTo(page, RESTS_AT);

    await page.getByRole('button', { name: 'Search' }).click();
    await page.getByRole('search').getByRole('textbox').fill(SEARCH_TERM);
    await showsRowsOf(page, SEARCH_RESULTS);
    // The results are their own list: they start at the top, and scrolling them
    // must not be mistaken for scrolling the list underneath.
    await expect.poll(() => pageScrollY(page)).toBe(0);

    // The bar's ✕ is a two-step contract on a phone: the first tap empties the
    // box, the second ends the search and closes the bar.
    await page.getByRole('button', { name: 'Clear search' }).click();
    await page.getByRole('button', { name: 'Close search' }).click();

    await showsRowsOf(page, TAG_LIST);
    await expect.poll(() => pageScrollY(page)).toBe(RESTS_AT);
  });
});
