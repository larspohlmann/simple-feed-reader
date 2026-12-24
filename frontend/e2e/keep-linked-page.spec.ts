import { expect, Page, test } from '@playwright/test';
import type { OpenedUrl } from '../src/app/reader/opened-page-api';
import { A_READER_TOKEN, aLinkCard } from '../src/testing/entry-testing';
import { nextFrames, settleAnimations } from './support/animations';
import {
  entryDetailJson,
  entryWire,
  linkedPageJson,
  readerFailedJson,
  stubEntryStates,
  stubOneFeedReader,
} from './support/reader';
import { pageScrollY, scrollPageTo } from './support/scroll';

const PHONE = { width: 390, height: 844 };
const READING_POSITION_PX = 600;
const POSITION_TOLERANCE_PX = 2;
const LINK = aLinkCard();

const POST = entryWire({
  id: 7201,
  title: 'A post sharing a link',
  subscriptionId: 1,
  share: 'link',
  linkCards: [LINK],
});
const SAVED = entryWire({
  id: 7202,
  title: 'The linked story',
  url: LINK.url,
  subscriptionId: 1,
  isKept: true,
});
const PAGE_BODY = Array.from(
  { length: 60 },
  (_, index) => `<p>Linked page paragraph ${index}, one of many that run past a screen.</p>`,
).join('');

test.use({ viewport: PHONE, isMobile: true, hasTouch: true });

async function stubKeepableLink(page: Page): Promise<string[]> {
  const entryTextAsks: string[] = [];
  await stubOneFeedReader(page, 'Fixture feed');
  await stubEntryStates(page, [POST, SAVED]);
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.fulfill({ json: { entries: [POST], nextCursor: null } }),
  );
  await page.route(`**/api/entries/${POST.id}`, async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    await route.fulfill({ json: entryDetailJson(POST, '<p>The post body</p>') });
  });
  await page.route(`**/api/entries/${SAVED.id}`, async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    await route.fulfill({ json: entryDetailJson(SAVED, '<p>The saved entry’s own body</p>') });
  });
  await page.route('**/api/entries/*/reader', async (route) => {
    entryTextAsks.push(route.request().url());
    await route.fulfill({ json: readerFailedJson('unextractable') });
  });
  await page.route('**/api/reader/open', async (route) => {
    const opened: OpenedUrl = {
      entryId: null,
      link: { url: LINK.url, readerToken: A_READER_TOKEN },
    };
    await route.fulfill({ json: opened });
  });
  await page.route('**/api/reader/save', (route) => route.fulfill({ json: { entryId: SAVED.id } }));
  await page.route('**/api/reader', (route) =>
    route.fulfill({
      headers: { 'Reader-Version': 'e2e-1' },
      json: linkedPageJson(LINK.url, { contentHtml: PAGE_BODY }),
    }),
  );
  return entryTextAsks;
}

test('a kept page opens as the saved article with its text, position and labels in place', async ({
  page,
}) => {
  const entryTextAsks = await stubKeepableLink(page);
  await page.goto('/');
  await page.locator('app-link-card button.open-in-reader').click();
  const linkReader = page.locator('app-link-reader');
  await expect(linkReader).toContainText('Linked page paragraph 0');
  await expect(linkReader.getByRole('button', { name: 'Labels', exact: true })).toHaveCount(0);
  await settleAnimations(page.locator('html'));
  await scrollPageTo(page, READING_POSITION_PX);

  await linkReader
    .locator('.corner-actions')
    .getByRole('button', { name: 'Keep', exact: true })
    .tap();

  const savedArticle = page.locator('app-reader-view');
  await expect(savedArticle).toContainText('Linked page paragraph 0');
  await expect(linkReader).toHaveCount(0);
  await expect
    .poll(async () => Math.abs((await pageScrollY(page)) - READING_POSITION_PX))
    .toBeLessThanOrEqual(POSITION_TOLERANCE_PX);
  await nextFrames(page);
  await settleAnimations(savedArticle);
  const labels = savedArticle
    .locator('.corner-actions')
    .getByRole('button', { name: 'Labels', exact: true });
  await expect(labels).toBeVisible();
  await expect(labels).toBeInViewport();
  expect(entryTextAsks).toEqual([]);
});
