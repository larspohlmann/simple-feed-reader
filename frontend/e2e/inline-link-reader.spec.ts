import { expect, Locator, Page, test } from '@playwright/test';
import type { CommentsResponse } from '../src/app/reader/entry-comment';
import type { OpenedUrl } from '../src/app/reader/opened-page-api';
import { A_READER_TOKEN, anEntryComment } from '../src/testing/entry-testing';
import { nextFrames, settleAnimations } from './support/animations';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { entryWire, stubOneArticle, stubOneFeedReader } from './support/reader';
import { pageScrollY } from './support/scroll';

// #3137: with the account's preference on, a link in an article's text or its comments opens in the
// reader, from a bubble with a mouse and from a sheet under a held finger. Every read is stubbed.
const DESKTOP = { width: 1280, height: 900 };
const PHONE = { width: 390, height: 844 };

const BODY_LINK = 'https://news.test/from-the-text';
const COMMENT_LINK = 'https://news.test/from-a-comment';
const COMMENT_COUNT = 30;
const LINKED_PARAGRAPH = 20;
const BACK_TOLERANCE_PX = 2;
/** Twice the wait before the bubble shows. */
const HOVER_WITHOUT_BUBBLE_MS = 600;
/** Past the 500 ms that make a touch a hold. */
const HOLD_MS = 600;

const POST = entryWire({
  id: 7101,
  title: 'A post full of links',
  subscriptionId: 1,
  comments: 'auto',
  commentCount: COMMENT_COUNT,
  discussionUrl: 'https://discussion.invalid/7101',
});

const LONG_BODY = Array.from({ length: 40 }, (_, index) =>
  index === LINKED_PARAGRAPH
    ? `<p>Paragraph ${index}, with <a href="${BODY_LINK}">a link in the text</a>.</p>`
    : `<p>Paragraph ${index}, one of many that make the article run past a screen.</p>`,
).join('');

const COMMENTS: CommentsResponse = {
  status: 'ok',
  fetchedAt: '2026-08-01T12:50:34+00:00',
  omitted: 0,
  comments: Array.from({ length: COMMENT_COUNT }, (_, index) =>
    anEntryComment({
      author: `Commenter ${index + 1}`,
      html:
        index === COMMENT_COUNT - 1
          ? `<p>The last comment, with <a href="${COMMENT_LINK}">a link in a comment</a>.</p>`
          : `<p>Comment number ${index + 1}.</p>`,
    }),
  ),
};

const LINKED_PAGE = {
  status: 'ok',
  url: BODY_LINK,
  title: 'The linked page',
  byline: null,
  siteName: 'news.test',
  contentHtml: '<p>Linked page body</p>',
  excerpt: null,
  paywalled: false,
  originalHero: null,
  extractedAt: '2026-08-01T12:50:34+00:00',
};

async function stubPostWithLinks(page: Page, articleLinkMenu: boolean): Promise<void> {
  await stubOneFeedReader(page, 'Fixture feed');
  await stubAccountProfile(page, { articleLinkMenu });
  await presetLocalStorage(page, { 'sfr.layout': 'list' });
  await page.context().route('https://news.test/**', (route) => route.fulfill({ body: '' }));
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.fulfill({ json: { entries: [POST], nextCursor: null } }),
  );
  await stubOneArticle(page, POST, LONG_BODY);
  await page.route(
    (url) => url.pathname === `/api/entries/${POST.id}/comments`,
    (route) => route.fulfill({ json: COMMENTS }),
  );
  await page.route('**/api/reader/open', async (route) => {
    const { url } = route.request().postDataJSON() as { url: string };
    const opened: OpenedUrl = { entryId: null, link: { url, readerToken: A_READER_TOKEN } };
    await route.fulfill({ json: opened });
  });
  await page.route('**/api/reader', (route) => route.fulfill({ json: LINKED_PAGE }));
}

async function openPostWithLinks(page: Page, { articleLinkMenu = true } = {}): Promise<void> {
  await stubPostWithLinks(page, articleLinkMenu);
  const profileLoaded = page.waitForResponse((response) => response.url().endsWith('/api/me'));
  await page.goto('/?subscription=1');
  await profileLoaded;
  await page.locator('app-entry-list').getByText(POST.title, { exact: true }).click();
  await expect(page.locator('app-entry-comments li.comment')).toHaveCount(COMMENT_COUNT);
  await settleAnimations(page.locator('html'));
}

function findLink(page: Page, name: string): Locator {
  return page.locator('app-reader-view').getByRole('link', { name, exact: true });
}

/** Brings the link to the middle of the screen, so nothing needs to scroll before it is pointed at. */
async function scrollToLink(page: Page, link: Locator): Promise<number> {
  await link.evaluate((element) => element.scrollIntoView({ block: 'center' }));
  await nextFrames(page);
  const offset = await pageScrollY(page);
  expect(offset, 'the link is on the first screen, so back would prove nothing').toBeGreaterThan(0);
  return offset;
}

function findOpenInReader(page: Page): Locator {
  return page.getByRole('button', { name: 'Open in reader', exact: true });
}

async function expectLinkedPage(page: Page, url: string): Promise<void> {
  await expect(page.locator('app-link-reader')).toContainText('Linked page body');
  await expect
    .poll(() => new URL(page.url()).searchParams.get('link'))
    .toBe(`${A_READER_TOKEN}~${url}`);
}

async function goBackToArticle(page: Page): Promise<void> {
  const linkReader = page.locator('app-link-reader');
  await linkReader
    .locator('.bar')
    .getByRole('button', { name: 'Back to article', exact: true })
    .click();
  await expect(linkReader).toHaveCount(0);
}

async function expectPageBackAt(page: Page, offset: number): Promise<void> {
  await expect
    .poll(async () => Math.abs((await pageScrollY(page)) - offset))
    .toBeLessThanOrEqual(BACK_TOLERANCE_PX);
}

/** A finger rests on the link and lifts, as the browser itself reports it. */
async function holdLink(page: Page, link: Locator): Promise<void> {
  const box = (await link.boundingBox())!;
  const finger = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
  const devtools = await page.context().newCDPSession(page);
  await devtools.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [finger] });
  await page.waitForTimeout(HOLD_MS);
  await devtools.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
}

test.describe('With a mouse', () => {
  test.use({ viewport: DESKTOP });

  for (const { place, name, url } of [
    { place: 'the text', name: 'a link in the text', url: BODY_LINK },
    { place: 'the last comment', name: 'a link in a comment', url: COMMENT_LINK },
  ]) {
    test(`a link in ${place} opens in the reader, and back returns to it`, async ({ page }) => {
      await openPostWithLinks(page);
      const link = findLink(page, name);
      const offset = await scrollToLink(page, link);

      await link.hover();
      await findOpenInReader(page).click();
      await expectLinkedPage(page, url);
      expect(await pageScrollY(page)).toBe(0);

      await goBackToArticle(page);
      await expectPageBackAt(page, offset);
      await expect(link).toBeInViewport();
    });
  }

  test('a hovered link shows no bubble while the preference is off', async ({ page }) => {
    await openPostWithLinks(page, { articleLinkMenu: false });
    const link = findLink(page, 'a link in the text');
    await scrollToLink(page, link);

    await link.hover();
    await page.waitForTimeout(HOVER_WITHOUT_BUBBLE_MS);

    expect(await link.evaluate((element) => element.matches(':hover'))).toBe(true);
    await expect(findOpenInReader(page)).toHaveCount(0);
  });
});

test.describe('With a finger', () => {
  test.use({ viewport: PHONE, isMobile: true, hasTouch: true });

  test('a held link lists its actions in a sheet and opens in the reader', async ({ page }) => {
    await page.addInitScript(() =>
      Object.defineProperty(navigator, 'share', { value: () => Promise.resolve() }),
    );
    await openPostWithLinks(page);
    const link = findLink(page, 'a link in the text');
    await scrollToLink(page, link);

    await holdLink(page, link);

    const sheet = page.getByRole('menu', { name: 'news.test', exact: true });
    const actions = sheet.getByRole('menuitem');
    await expect(actions).toHaveCount(4);
    for (const [index, name] of [
      'Open in reader',
      'Open original',
      'Copy link',
      'Share',
    ].entries()) {
      await expect(actions.nth(index)).toHaveAccessibleName(name);
    }

    await sheet.getByRole('menuitem', { name: 'Open in reader', exact: true }).tap();
    await expectLinkedPage(page, BODY_LINK);
    expect(page.context().pages()).toHaveLength(1);
  });
});
