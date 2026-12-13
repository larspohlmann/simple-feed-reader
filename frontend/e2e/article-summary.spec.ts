import { test, expect, Page } from '@playwright/test';
import { signInWithLayout } from './support/auth';
import { entryDetailJson, entryWire, stubOneArticle } from './support/reader';
import type { SavedSummary } from '../src/app/reader/article/summary/summary.models';

const TITLE = 'A fixture article long enough to summarise';

const BODY = Array.from(
  { length: 12 },
  (_, index) =>
    `<p>Paragraph ${index + 1}. ${'The council met again to weigh the plan for the old harbour. '.repeat(2)}</p>`,
).join('');

const ENTRY = entryWire({ id: 1, title: TITLE, url: 'https://fixtures.invalid/1' });

const WRITTEN: SavedSummary = {
  text: 'The council weighs the harbour plan again.',
  source: 'original',
  model: 'Stub Model',
  createdAt: '2026-12-12T10:00:00Z',
};

function serverEvents(): string {
  return [
    `event: delta\ndata: ${JSON.stringify({ text: 'The council weighs' })}\n\n`,
    `event: delta\ndata: ${JSON.stringify({ text: 'The council weighs the harbour plan' })}\n\n`,
    `event: done\ndata: ${JSON.stringify(WRITTEN)}\n\n`,
  ].join('');
}

/** `/api/me` with summaries on, so the link is offered whatever the account's own settings say. */
async function stubSummariesAvailable(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/me',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const response = await route.fetch();
      const profile = await response.json();
      await route.fulfill({
        response,
        json: {
          ...profile,
          ai: { ...profile.ai, summaries: { available: true, model: 'Stub Model' } },
        },
      });
    },
  );
}

async function stubSavedSummary(page: Page, summary: SavedSummary): Promise<void> {
  await page.route('**/api/entries/1', async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    await route.fulfill({ json: { ...entryDetailJson(ENTRY, BODY), aiSummary: summary } });
  });
}

async function openArticle(page: Page) {
  await page.getByText(TITLE.slice(0, 30)).first().click();
  const pane = page.locator('app-reader-view');
  await expect(pane.locator('.content p').first()).toBeVisible();
  return pane;
}

test.beforeEach(async ({ page }) => {
  await stubSummariesAvailable(page);
  await stubOneArticle(page, ENTRY, BODY);
});

test('the action row link writes a summary that streams into the card', async ({ page }) => {
  const signedIn = await signInWithLayout(page, 'list');
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin)');
  let release: () => void = () => undefined;
  const released = new Promise<void>((resolve) => (release = resolve));
  let posted: unknown = null;
  await page.route('**/api/entries/1/summary', async (route) => {
    posted = route.request().postDataJSON();
    await released;
    await route.fulfill({
      headers: { 'content-type': 'text/event-stream' },
      body: serverEvents(),
    });
  });

  const pane = await openArticle(page);
  const link = pane.locator('.actions').getByRole('button', { name: 'Summary', exact: true });
  await link.click();
  const summary = pane.locator('app-article-summary');

  await expect(summary.getByText('Writing summary…')).toBeVisible();
  expect(posted).toEqual({ text: expect.stringContaining('old harbour'), source: 'original' });

  release();
  const head = summary.getByRole('button', { name: /AI summary/ });
  await expect(head).toHaveAttribute('aria-expanded', 'true');
  await expect(summary.locator('.text')).toHaveText(WRITTEN.text);
  await expect(summary.getByRole('button', { name: 'Regenerate' })).toBeVisible();
  await expect(link).toHaveCount(0);

  const announcer = page.locator('.cdk-live-announcer-element');
  await expect(announcer).toHaveText(WRITTEN.text);
  const box = await announcer.boundingBox();
  expect(box?.width).toBeLessThanOrEqual(1);
  expect(box?.height).toBeLessThanOrEqual(1);
});

test('a saved summary opens collapsed and expands without a request', async ({ page }) => {
  await stubSavedSummary(page, WRITTEN);
  const signedIn = await signInWithLayout(page, 'list');
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin)');
  let requested = false;
  await page.route('**/api/entries/1/summary', (route) => {
    requested = true;
    return route.abort();
  });

  const summary = (await openArticle(page)).locator('app-article-summary');
  const head = summary.getByRole('button', { name: /AI summary/ });
  await expect(head).toHaveAttribute('aria-expanded', 'false');
  await expect(summary.locator('.text')).toHaveCount(0);

  await head.click();

  await expect(head).toHaveAttribute('aria-expanded', 'true');
  await expect(summary.locator('.text')).toHaveText(WRITTEN.text);
  expect(requested).toBe(false);
});
