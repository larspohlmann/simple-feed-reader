import { expect, Locator, Page, test } from '@playwright/test';
import type { CommentsResponse } from '../src/app/reader/entry-comment';
import type { OpenedUrl } from '../src/app/reader/opened-page-api';
import { A_READER_TOKEN, anEntryComment } from '../src/testing/entry-testing';
import { nextFrames, settleAnimations } from './support/animations';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import {
  entryWire,
  goBackToArticle,
  linkedPageJson,
  stubOneArticle,
  stubOneFeedReader,
} from './support/reader';
import { pageScrollY } from './support/scroll';

const DESKTOP = { width: 1280, height: 900 };
const PHONE = { width: 390, height: 844 };

const LINKED_HOST = 'news.test';
const BODY_LINK = `https://${LINKED_HOST}/from-the-text`;
const COMMENT_LINK = `https://${LINKED_HOST}/from-a-comment`;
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

async function stubPostWithLinks(page: Page, articleLinkMenu: boolean): Promise<void> {
  await stubOneFeedReader(page, 'Fixture feed');
  await stubAccountProfile(page, { articleLinkMenu });
  await presetLocalStorage(page, { 'sfr.layout': 'list' });
  await page.context().route(`https://${LINKED_HOST}/**`, (route) => route.fulfill({ body: '' }));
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
  await page.route('**/api/reader', async (route) => {
    const { url } = route.request().postDataJSON() as { url: string };
    await route.fulfill({ json: linkedPageJson(url) });
  });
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

async function scrollToLink(page: Page, link: Locator): Promise<number> {
  await link.evaluate((element) => element.scrollIntoView({ block: 'center' }));
  await nextFrames(page);
  const offset = await pageScrollY(page);
  expect(offset, 'the link is on the first screen, so back would prove nothing').toBeGreaterThan(0);
  return offset;
}

function findOpenInReader(page: Page): Locator {
  return page.getByRole('button', { name: `Open in reader ${LINKED_HOST}`, exact: true });
}

async function expectLinkedPage(page: Page, url: string): Promise<void> {
  await expect(page.locator('app-link-reader')).toContainText('Linked page body');
  await expect
    .poll(() => new URL(page.url()).searchParams.get('link'))
    .toBe(`${A_READER_TOKEN}~${url}`);
}

async function expectPageBackAt(page: Page, offset: number): Promise<void> {
  await expect
    .poll(async () => Math.abs((await pageScrollY(page)) - offset))
    .toBeLessThanOrEqual(BACK_TOLERANCE_PX);
}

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
      await expect.poll(() => pageScrollY(page)).toBe(0);

      await goBackToArticle(page);
      await expect(page.locator('app-link-reader')).toHaveCount(0);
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

    const openedTabs: string[] = [];
    page.context().on('page', (tab) => openedTabs.push(tab.url()));
    await holdLink(page, link);

    const sheet = page.getByRole('menu', { name: LINKED_HOST, exact: true });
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
    expect(openedTabs).toEqual([]);
  });
});
