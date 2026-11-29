import { test, expect, Page } from '@playwright/test';
import { signInAsAdmin } from './support/auth';
import { entryWire } from './support/reader';

const LIST_ENTRIES = [
  entryWire({ id: 1, title: 'Fixture entry one' }),
  entryWire({ id: 2, title: 'Fixture entry two' }),
];

const MUTED_ENTRY = entryWire({
  id: 3,
  title: 'Fixture muted entry',
  mutedBy: { kind: 'words', term: '(g+)' },
});

const MATCHING_TERM = { id: 1, kind: 'words', term: '(g+)', mutedCount: 0, backfilling: true };

async function stubEntries(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const muted = new URL(route.request().url()).searchParams.get('muted') === '1';
      await route.fulfill({
        json: muted
          ? { entries: [MUTED_ENTRY], nextCursor: null }
          : { entries: LIST_ENTRIES, nextCursor: null, mutedCount: 1 },
      });
    },
  );
}

test('the chip opens the muted page and back returns to the list', async ({ page }) => {
  await stubEntries(page);
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/?view=all');
  await page.getByRole('link', { name: '1 muted', exact: true }).click();

  await expect(page.getByRole('heading', { name: 'Muted in All items' })).toBeVisible();
  await expect(page.getByText('Muted for “(g+)”')).toBeVisible();

  const layer = page.locator('app-muted-layer');
  await expect(layer.locator('app-entry-row')).toHaveCount(1);
  await expect(layer.locator('app-magazine-block')).toHaveCount(0);

  await page.goBack();
  await expect(page.getByRole('heading', { name: 'Muted in All items' })).toBeHidden();
  await expect(page).not.toHaveURL(/muted=1/);
  await expect(page).toHaveURL(/view=all/);
  await expect(page.getByText('Fixture entry one')).toBeVisible();
  await expect(page.getByText('Fixture entry two')).toBeVisible();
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
  await expect(row).toContainText('Matching…');
  expect(posted).toEqual({ kind: 'words', term: '(g+)' });
});
