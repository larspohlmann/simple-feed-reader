import { test, expect, Page } from '@playwright/test';
import { signInAsAdmin } from './support/auth';
import { entryWire, stubEntryStates } from './support/reader';

const LIST_ENTRIES = [
  entryWire({ id: 1, title: 'Fixture entry one' }),
  entryWire({ id: 2, title: 'Fixture entry two' }),
];

const MUTED_ENTRY = {
  ...entryWire({ id: 3, title: 'Fixture muted entry' }),
  mutedBy: { kind: 'words', term: '(g+)' },
};

const ALL_FEEDS = { allFeeds: true, subscriptionIds: [] };

const MATCHING_TERM = {
  id: 1,
  kind: 'words',
  term: '(g+)',
  mutedCount: 0,
  backfilling: true,
  ...ALL_FEEDS,
};

const HIDING_TERM = {
  id: 5,
  kind: 'words',
  term: '(g+)',
  mutedCount: 1,
  backfilling: false,
  ...ALL_FEEDS,
};

/** Answers the muted list with one row, and records the term each muted request narrowed to. */
async function stubEntries(page: Page): Promise<(string | null)[]> {
  const mutedTerms: (string | null)[] = [];
  await stubEntryStates(page, [MUTED_ENTRY, ...LIST_ENTRIES]);
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const params = new URL(route.request().url()).searchParams;
      const muted = params.get('muted') === '1';
      const mutedTerm = params.get('mutedTerm');
      if (muted) mutedTerms.push(mutedTerm);
      const named = mutedTerm === null ? {} : { mutedTerm: { kind: 'words', term: '(g+)' } };
      await route.fulfill({
        json: { entries: muted ? [MUTED_ENTRY] : LIST_ENTRIES, nextCursor: null, ...named },
      });
    },
  );
  return mutedTerms;
}

async function stubTerms(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/me/muted-terms',
    (route) => route.fulfill({ json: { terms: [HIDING_TERM] } }),
  );
}

test('the reader offers no way to muted posts', async ({ page }) => {
  await stubEntries(page);
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/?view=all');
  await expect(page.getByText('Fixture entry one')).toBeVisible();
  await expect(page.getByRole('link', { name: /muted/i })).toHaveCount(0);
});

test("a term's hidden count opens what it hides as a Settings page, and Back returns", async ({
  page,
}) => {
  const mutedTerms = await stubEntries(page);
  await stubTerms(page);
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/settings/muted-terms');
  await page
    .getByTestId('muted-term-row')
    .getByRole('link', { name: '1 hidden', exact: true })
    .click();

  await expect(page).toHaveURL(/\/settings\/muted-terms\/hidden\/5$/);
  await expect(page.getByRole('navigation', { name: 'Settings' })).toBeVisible();
  await expect(page.locator('app-sidebar')).toHaveCount(0);
  await expect(page.getByText('Muted for “(g+)”')).toBeVisible();
  const rows = page.getByTestId('muted-post');
  await expect(rows).toHaveCount(1);
  await expect(rows).toContainText('Fixture muted entry');
  await expect(page.getByTestId('muted-post-reason')).toHaveCount(0);
  expect(mutedTerms).toEqual(['5']);

  await page.getByTestId('muted-posts-back').click();
  await expect(page).toHaveURL(/\/settings\/muted-terms$/);
  await expect(page.getByTestId('muted-term-row')).toBeVisible();

  await page.goBack();
  await expect(page).toHaveURL(/\/settings\/muted-terms\/hidden\/5$/);
  await page.goBack();
  await expect(page).toHaveURL(/\/settings\/muted-terms$/);
});

test("an account term's Back returns to the Account tab", async ({ page }) => {
  const wordsTerm = {
    id: 4,
    kind: 'words',
    term: 'crypto',
    mutedCount: 2,
    backfilling: false,
    ...ALL_FEEDS,
  };
  const accountTerm = {
    id: 6,
    kind: 'account',
    term: 'alice',
    mutedCount: 1,
    backfilling: false,
    ...ALL_FEEDS,
  };
  await stubEntryStates(page, [MUTED_ENTRY, ...LIST_ENTRIES]);
  await page.route(
    (url) => url.pathname === '/api/me/muted-terms',
    (route) => route.fulfill({ json: { terms: [wordsTerm, accountTerm] } }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) =>
      route.fulfill({
        json: {
          entries: [MUTED_ENTRY],
          nextCursor: null,
          mutedTerm: { kind: 'account', term: 'alice' },
        },
      }),
  );
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/settings/muted-terms');
  const accountTab = page
    .getByRole('group', { name: 'Muted terms' })
    .getByRole('link', { name: /^Account/ });
  await accountTab.click();

  await expect(page).toHaveURL(/\/settings\/muted-terms\?kind=account$/);
  const rows = page.getByTestId('muted-term-row');
  await expect(rows).toHaveCount(1);
  await expect(rows).toContainText('alice');

  await rows.getByRole('link', { name: '1 hidden', exact: true }).click();
  await expect(page).toHaveURL(/\/settings\/muted-terms\/hidden\/6\?kind=account$/);

  await page.getByTestId('muted-posts-back').click();
  await expect(page).toHaveURL(/\/settings\/muted-terms\?kind=account$/);
  await expect(accountTab).toHaveAttribute('aria-current', 'true');
  await expect(rows).toHaveCount(1);
});

test('"Show all muted posts" lists every term\'s posts, each with its reason', async ({ page }) => {
  const mutedTerms = await stubEntries(page);
  await stubTerms(page);
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/settings/muted-terms');
  await page.getByRole('link', { name: 'Show all muted posts', exact: true }).click();

  await expect(page).toHaveURL(/\/settings\/muted-terms\/hidden$/);
  await expect(page.getByText('Muted posts', { exact: true })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Settings' })).toBeVisible();
  await expect(page.locator('app-sidebar')).toHaveCount(0);
  await expect(page.getByTestId('muted-post')).toHaveCount(1);
  await expect(page.getByTestId('muted-post-reason')).toHaveText('Muted for “(g+)”');
  await expect(page.getByTestId('muted-post-source')).toContainText('Fixture feed');
  expect(mutedTerms).toEqual([null]);
});

test('settings adds a muted term', async ({ page }) => {
  // The list answers from what was added, so the page needs no poll to show the new term.
  let terms: unknown[] = [];
  let posted: unknown = null;
  await page.route(
    (url) => url.pathname === '/api/me/muted-terms',
    async (route) => {
      if (route.request().method() === 'POST') {
        posted = route.request().postDataJSON();
        terms = [MATCHING_TERM];
        return route.fulfill({ status: 201, json: { term: MATCHING_TERM } });
      }
      await route.fulfill({ json: { terms } });
    },
  );
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/settings/muted-terms');
  await expect(page.getByTestId('muted-terms-empty')).toBeVisible();

  await page.getByTestId('muted-term-input').fill('(g+)');
  await page.getByRole('button', { name: 'Mute', exact: true }).click();

  const row = page.getByTestId('muted-term-row');
  await expect(row).toContainText('(g+)');
  await expect(row).toContainText('Matching');
  await expect(row.getByTestId('muted-term-matching')).toBeAttached();
  expect(posted).toEqual({ kind: 'words', term: '(g+)', ...ALL_FEEDS });
});
