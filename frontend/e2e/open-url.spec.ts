import { test, expect, Locator, Page } from '@playwright/test';
import { A_READER_TOKEN } from '../src/testing/entry-testing';
import type { OpenedUrl } from '../src/app/reader/opened-page-api';
import { nextFrames } from './support/animations';
import {
  STUB_TOKEN,
  presetLocalStorage,
  stubAccountApi,
  stubAccountProfile,
  stubAuthToken,
} from './support/auth';
import { stubOneFeedApi, subscriptionsJson } from './support/reader';

const PAGE_URL = 'https://news.test/story?id=7&x=a%20b#part';
const OPEN_ADDRESS = `/?open=${encodeURIComponent(PAGE_URL)}`;

const OPENED: OpenedUrl = { entryId: null, link: { url: PAGE_URL, readerToken: A_READER_TOKEN } };

const OPENED_PAGE = {
  status: 'ok',
  url: PAGE_URL,
  title: 'The opened story',
  byline: null,
  siteName: 'news.test',
  contentHtml: '<p>Opened page body</p>',
  excerpt: null,
  paywalled: false,
  originalHero: null,
  extractedAt: '2026-08-01T12:50:34+00:00',
};

test.use({ viewport: { width: 1280, height: 900 } });

/** Answers with the URLs the reader asked about: to open one, and whether the user has its page saved. */
async function stubOpenedPage(page: Page): Promise<Set<string>> {
  const asked = new Set<string>();
  await stubOneFeedApi(page, 'Fixture feed');
  await page.route('**/api/reader/open', (route) => {
    asked.add((route.request().postDataJSON() as { url: string }).url);
    return route.fulfill({ json: OPENED });
  });
  await page.route('**/api/reader', (route) => route.fulfill({ json: OPENED_PAGE }));
  return asked;
}

async function expectOpenedPage(page: Page): Promise<void> {
  await expect(page.locator('app-link-reader')).toContainText('Opened page body');
  await expect
    .poll(() => new URL(page.url()).searchParams.get('link'))
    .toBe(`${A_READER_TOKEN}~${PAGE_URL}`);
  expect(new URL(page.url()).searchParams.has('open')).toBe(false);
}

async function boxOf(locator: Locator) {
  const { x, y, width, height } = (await locator.boundingBox())!;
  return { left: x, right: x + width, top: y, bottom: y + height };
}

test('an address opens the page it names, and closing it shows the list', async ({ page }) => {
  await stubAuthToken(page);
  const asked = await stubOpenedPage(page);
  await page.goto(OPEN_ADDRESS);

  await expectOpenedPage(page);

  const linkReader = page.locator('app-link-reader');
  await linkReader
    .locator('.bar')
    .getByRole('button', { name: 'Back to list', exact: true })
    .click();
  await expect(linkReader).toHaveCount(0);
  await expect(page.locator('app-entry-list')).toBeVisible();
  expect(new URL(page.url()).search).toBe('');
  expect(asked).toEqual(new Set([PAGE_URL]));
});

test('the browser back button never opens the page a second time', async ({ page }) => {
  await stubAuthToken(page);
  const asked = await stubOpenedPage(page);
  await page.goto('/?view=kept');
  await expect(page.locator('app-entry-list')).toBeVisible();
  await page.goto(OPEN_ADDRESS);
  await expectOpenedPage(page);

  await page.goBack();

  await expect(page).toHaveURL(/\/\?view=kept$/);
  await expect(page.locator('app-entry-list')).toBeVisible();
  await expect(page.locator('app-link-reader')).toHaveCount(0);
  expect(asked).toEqual(new Set([PAGE_URL]));
});

test('a link the server refuses shows that the page could not be read', async ({ page }) => {
  await stubAuthToken(page);
  await stubOneFeedApi(page, 'Fixture feed');
  await page.route('**/api/reader', (route) =>
    route.fulfill({
      status: 404,
      contentType: 'application/problem+json',
      json: { type: 'not_found', title: 'Not Found', status: 404 },
    }),
  );
  await page.goto(`/?link=${encodeURIComponent(`${A_READER_TOKEN}~${PAGE_URL}`)}`);

  await expect(page.locator('app-link-reader .reader-fallback')).toContainText(
    'This page could not be read here.',
  );
});

test('signed out, the login leads to the page the address names', async ({ page }) => {
  await stubAccountApi(page);
  const asked = await stubOpenedPage(page);
  await page.route('**/api/auth/login', (route) => route.fulfill({ json: { token: STUB_TOKEN } }));
  await page.goto(OPEN_ADDRESS);
  await expect(page).toHaveURL(/\/login$/);
  expect(asked).toEqual(new Set());

  await page.locator('input[type=email]').fill('reader@example.com');
  await page.locator('input[type=password]').fill('stubbed-password');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();

  await expectOpenedPage(page);
  expect(asked).toEqual(new Set([PAGE_URL]));
});

test('a reader without feeds is sent to the feed picker only after closing the page', async ({
  page,
}) => {
  await stubAuthToken(page);
  await stubAccountProfile(page, {}, { profile: { catalog: { hasEntries: true } } });
  const asked = await stubOpenedPage(page);
  await page.route(/\/api\/subscriptions(?:[?#]|$)/, (route) =>
    route.fulfill({ json: subscriptionsJson([]) }),
  );
  const accountRead = page.waitForResponse((response) => /\/api\/me$/.test(response.url()));
  const subscriptionsRead = page.waitForResponse((response) =>
    /\/api\/subscriptions$/.test(response.url()),
  );
  await page.goto(OPEN_ADDRESS);
  await Promise.all([accountRead, subscriptionsRead]);

  await expectOpenedPage(page);
  await nextFrames(page);
  await expectOpenedPage(page);
  expect(asked).toEqual(new Set([PAGE_URL]));

  await page
    .locator('app-link-reader .bar')
    .getByRole('button', { name: 'Back to list', exact: true })
    .click();
  await expect(page).toHaveURL(/\/discover$/);
});

test('the sidebar button asks for an address and opens its page', async ({ page }) => {
  await stubAuthToken(page);
  const asked = await stubOpenedPage(page);
  await page.goto('/');
  await page.locator('.search-card').getByRole('button', { name: 'Open a web page' }).click();

  const dialog = page.getByRole('dialog', { name: 'Open a web page' });
  const address = dialog.getByRole('textbox', { name: 'Web address' });
  await expect(address).toBeFocused();
  await address.fill(PAGE_URL);
  await dialog.getByRole('button', { name: 'Open', exact: true }).click();

  await expectOpenedPage(page);
  await expect(dialog).toHaveCount(0);
  expect(asked).toEqual(new Set([PAGE_URL]));

  await page.goBack();
  await expect(page.locator('app-link-reader')).toHaveCount(0);
  await expect(page.locator('app-entry-list')).toBeVisible();
});

test('Enter in the field opens the typed address, not the copied one', async ({ page }) => {
  await page.addInitScript(() => {
    navigator.clipboard.readText = () => Promise.resolve('https://copied.test/');
  });
  await stubAuthToken(page);
  const asked = await stubOpenedPage(page);
  await page.goto('/');
  await page.locator('.search-card').getByRole('button', { name: 'Open a web page' }).click();
  const dialog = page.getByRole('dialog', { name: 'Open a web page' });
  await expect(dialog.getByRole('button', { name: 'Paste and open' })).toBeVisible();

  await dialog.getByRole('textbox', { name: 'Web address' }).fill(PAGE_URL);
  await page.keyboard.press('Enter');

  await expectOpenedPage(page);
  expect(asked).toEqual(new Set([PAGE_URL]));
});

test('a refused address leaves the focus in the field that names it', async ({ page }) => {
  await stubAuthToken(page);
  await stubOneFeedApi(page, 'Fixture feed');
  await page.route('**/api/reader/open', (route) =>
    route.fulfill({
      status: 422,
      contentType: 'application/problem+json',
      json: {
        type: 'validation_error',
        title: 'Validation failed',
        status: 422,
        errors: { url: ['This is not a web address.'] },
      },
    }),
  );
  await page.goto('/');
  await page.locator('.search-card').getByRole('button', { name: 'Open a web page' }).click();
  const dialog = page.getByRole('dialog', { name: 'Open a web page' });
  const address = dialog.getByRole('textbox', { name: 'Web address' });
  await address.fill('nonsense');
  await dialog.getByRole('button', { name: 'Open', exact: true }).click();

  await expect(dialog.getByRole('alert')).toHaveText('This is not a web address.');
  await expect(address).toBeFocused();
  await expect(address).toBeEditable();
});

test.describe('on a phone', () => {
  test.use({ viewport: { width: 375, height: 812 } });

  test('the drawer button opens the page and leaves the drawer closed', async ({ page }) => {
    await stubAuthToken(page);
    const asked = await stubOpenedPage(page);
    await page.goto('/');
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    const drawer = page.locator('aside.sidebar');
    await expect(drawer).toHaveClass(/\bopen\b/);
    await drawer.getByRole('button', { name: 'Open a web page' }).click();

    const dialog = page.getByRole('dialog', { name: 'Open a web page' });
    await dialog.getByRole('textbox', { name: 'Web address' }).fill(PAGE_URL);
    await dialog.getByRole('button', { name: 'Open', exact: true }).click();

    await expectOpenedPage(page);
    await expect(dialog).toHaveCount(0);
    await expect(drawer).not.toHaveClass(/\bopen\b/);
    expect(asked).toEqual(new Set([PAGE_URL]));
  });

  test('the German dialog keeps paste on its own row and the footer on one', async ({ page }) => {
    await stubAuthToken(page);
    await presetLocalStorage(page, { 'sfr.lang': 'de' });
    await stubOneFeedApi(page, 'Fixture feed');
    await page.goto('/');
    await page.locator('app-reader-header button').first().click();
    await page
      .locator('aside.sidebar')
      .getByRole('button', { name: 'Webseite öffnen', exact: true })
      .click();

    const dialog = page.getByRole('dialog', { name: 'Webseite öffnen' });
    const footerButtons = dialog.locator('footer button');
    await expect(footerButtons).toHaveText(['Abbrechen', 'Öffnen']);
    const panel = await boxOf(dialog);
    const field = await boxOf(dialog.getByRole('textbox', { name: 'Webadresse' }));
    const paste = await boxOf(dialog.getByRole('button', { name: 'Einfügen und öffnen' }));
    const cancel = await boxOf(footerButtons.first());
    const open = await boxOf(footerButtons.last());

    expect(paste.left).toBeCloseTo(field.left, 1);
    expect(paste.right).toBeCloseTo(field.right, 1);
    expect(paste.top).toBeGreaterThanOrEqual(field.bottom);
    expect(cancel.top).toBeGreaterThanOrEqual(paste.bottom);
    expect(open.top).toBeCloseTo(cancel.top, 1);
    for (const box of [field, paste, cancel, open]) {
      expect(box.left).toBeGreaterThanOrEqual(panel.left);
      expect(box.right).toBeLessThanOrEqual(panel.right);
      expect(box.bottom).toBeLessThanOrEqual(panel.bottom);
    }
  });
});
