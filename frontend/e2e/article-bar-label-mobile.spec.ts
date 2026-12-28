import { type Page, expect, test } from '@playwright/test';
import { settleAnimations } from './support/animations';
import {
  entryDetailJson,
  entryWire,
  linkedPageJson,
  stubOneArticle,
  stubOneFeedReader,
} from './support/reader';

test.use({ viewport: { width: 375, height: 667 }, hasTouch: true, isMobile: true });

async function stubFixtureArticle(page: Page, entry: ReturnType<typeof entryWire>) {
  await stubOneFeedReader(page, 'Fixture feed');
  await stubOneArticle(page, entry, '<p>Feed body.</p>');
  await page.route('**/api/entries/*/reader', (route) =>
    route.fulfill({ json: linkedPageJson('https://news.test/1') }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.fulfill({ json: { entries: [entry], nextCursor: null } }),
  );
}

async function openArticle(page: Page): Promise<void> {
  await page.goto('/?subscription=1');
  await page.getByText('Fixture entry 1', { exact: true }).click();
  await expect(page.locator('app-reader-view .bar .nav')).toBeVisible();
  await settleAnimations(page.locator('html'));
}

const barButtons = (page: Page) =>
  page.locator('app-reader-view .bar .nav button').filter({ visible: true });

const PAGE_ACTIONS = ['Show original feed content', 'Reload article'];
const ENTRY_FLAGS = ['Labels', 'Keep', 'Favorite'];

async function expectUncutBar(page: Page, labels: string[]) {
  const actions = barButtons(page);
  await expect(actions).toHaveCount(labels.length);

  const pane = (await page.locator('app-reader-view app-article-page').boundingBox())!;
  const boxes = await actions.evaluateAll((buttons) =>
    buttons.map((button) => {
      const { width, height, top, right } = button.getBoundingClientRect();
      return { label: button.getAttribute('aria-label'), width, height, top, right };
    }),
  );

  expect(boxes.map(({ label }) => label)).toEqual(labels);
  for (const { label, width, height, top, right } of boxes) {
    expect.soft(width, `${label} width`).toBeCloseTo(44, 0);
    expect.soft(height, `${label} height`).toBeCloseTo(44, 0);
    expect.soft(top, `${label} top`).toBeCloseTo(boxes[0].top, 0);
    expect.soft(right, `${label} right edge`).toBeLessThanOrEqual(pane.x + pane.width);
  }
}

for (const { name, isKept } of [
  { name: 'a kept', isKept: true },
  { name: 'an unmarked', isKept: false },
]) {
  test(`the full article bar of ${name} entry stays one uncut row on a phone (#3152)`, async ({
    page,
  }) => {
    await stubFixtureArticle(page, entryWire({ id: 1, isKept }));
    await openArticle(page);

    await expectUncutBar(page, [...PAGE_ACTIONS, 'Share', ...ENTRY_FLAGS]);
  });
}

async function openAggregatorArticle(page: Page) {
  const entry = entryWire({ id: 1 });
  await stubFixtureArticle(page, entry);
  await page.route(`**/api/entries/${entry.id}`, (route) => {
    const detail = entryDetailJson(entry, '<p>Feed body.</p>');
    const articleSite = { name: 'A blog', url: 'https://blog.test/', iconUrl: null };
    return route.fulfill({ json: { ...detail, entry: { ...detail.entry, articleSite } } });
  });
  await openArticle(page);
}

test('the bar of an article on another site trades Share for Find feeds on a phone (#3310)', async ({
  page,
}) => {
  await openAggregatorArticle(page);

  await expectUncutBar(page, [...PAGE_ACTIONS, 'Find feeds', ...ENTRY_FLAGS]);
  await expect(page.locator('app-reader-view .corner-share')).toBeVisible();
});

test.describe('above the phone width', () => {
  test.use({ viewport: { width: 700, height: 667 } });

  test('that bar keeps Share beside Find feeds (#3310)', async ({ page }) => {
    await openAggregatorArticle(page);

    const bar = page.locator('app-reader-view .bar .nav');
    await expect(bar.getByRole('button', { name: 'Find feeds' })).toBeVisible();
    await expect(bar.getByRole('button', { name: 'Share' })).toBeVisible();
  });
});

test.describe('in a pane narrower than its window', () => {
  test.use({ viewport: { width: 768, height: 1024 } });

  test('the bar of an article on another site keeps Share in one uncut row (#3310)', async ({
    page,
  }) => {
    await openAggregatorArticle(page);

    await expectUncutBar(page, [...PAGE_ACTIONS, 'Share', 'Find feeds', ...ENTRY_FLAGS]);
  });

  test('the bar of a kept entry stays one uncut row (#3310)', async ({ page }) => {
    await stubFixtureArticle(page, entryWire({ id: 1, isKept: true }));
    await openArticle(page);

    await expectUncutBar(page, [...PAGE_ACTIONS, 'Share', ...ENTRY_FLAGS]);
  });
});

test.describe('in a wide pane', () => {
  test.use({ viewport: { width: 1280, height: 800 } });

  test('every bar button shows its label on one line (#3310)', async ({ page }) => {
    await openAggregatorArticle(page);

    await expect(barButtons(page)).toHaveCount(7);
    const lines = await barButtons(page)
      .locator('.txt')
      .evaluateAll((labels) =>
        labels.map((label) => {
          const text = document.createRange();
          text.selectNodeContents(label);
          return text.getClientRects().length;
        }),
      );
    expect(lines).toEqual(Array(7).fill(1));
  });
});
