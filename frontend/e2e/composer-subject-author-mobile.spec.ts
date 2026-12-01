import { expect, Locator, test } from '@playwright/test';
import type { ComposerContextDto } from '../src/app/reader/social/composer/composer-dto';
import type { SocialAccountRefDto } from '../src/app/reader/social-feed';
import {
  entryDetailJson,
  entryWire,
  oneFeedJson,
  readerFailedJson,
  stubOneFeedReader,
} from './support/reader';

const PHONE = { width: 375, height: 812 };

const ENTRY = entryWire({ id: 1, title: 'A story worth sharing' });

const ACCOUNT: SocialAccountRefDto = {
  id: 11,
  network: 'bluesky',
  handle: 'ada.bsky.invalid',
  status: 'connected',
  serviceUrl: 'https://bsky.invalid',
};

const CONTEXT: ComposerContextDto = {
  kind: 'link',
  accounts: [{ id: ACCOUNT.id, handle: ACCOUNT.handle }],
  accountId: ACCOUNT.id,
  canSend: true,
  maxCharacters: 300,
  visibility: null,
  text: '',
  subject: {
    kind: 'post',
    authorName: 'lars_pohlmann',
    authorHandle: '@lars_pohlmann@mastodon.social',
    excerpt: 'test',
    card: null,
  },
  lemmy: null,
};

async function lineCount(element: Locator): Promise<number> {
  return element.evaluate((node) => {
    const lineHeight = parseFloat(getComputedStyle(node).lineHeight);
    return Math.round(node.getBoundingClientRect().height / lineHeight);
  });
}

async function isTextCut(element: Locator): Promise<boolean> {
  return element.evaluate((node) => {
    const text = document.createRange();
    text.selectNodeContents(node);
    return text.getBoundingClientRect().width > node.getBoundingClientRect().width + 0.5;
  });
}

test('a replied-to name stays whole and its handle keeps one line on a phone (#2704)', async ({
  page,
}) => {
  await stubOneFeedReader(page, 'Fixture feed');
  await page.route(/\/api\/subscriptions(?:[?#]|$)/, (route) =>
    route.fulfill({ json: { ...oneFeedJson('Fixture feed'), socialAccounts: [ACCOUNT] } }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.fulfill({ json: { entries: [ENTRY], nextCursor: null } }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries/1',
    (route) =>
      route.request().method() === 'GET'
        ? route.fulfill({ json: entryDetailJson(ENTRY, '<p>The story body.</p>') })
        : route.fallback(),
  );
  await page.route('**/api/entries/*/reader', (route) =>
    route.fulfill({ json: readerFailedJson() }),
  );
  await page.route('**/api/client-errors', (route) => route.fulfill({ status: 204 }));
  await page.route(
    (url) => url.pathname === '/api/social/link-composer',
    (route) => route.fulfill({ json: CONTEXT }),
  );

  await page.setViewportSize(PHONE);
  await page.goto('/?subscription=1');
  await page.locator('app-entry-list').getByText(ENTRY.title, { exact: true }).click();
  await page.getByRole('button', { name: 'Share', exact: true }).first().click();
  await page.getByRole('menuitem', { name: 'Post on Bluesky' }).click();

  const author = page.locator('app-composer-subject .author');
  await expect(author).toBeVisible();
  expect(await lineCount(author.locator('.name'))).toBe(1);
  expect(await lineCount(author.locator('.handle'))).toBe(1);
  expect(await isTextCut(author.locator('.name'))).toBe(false);
});
