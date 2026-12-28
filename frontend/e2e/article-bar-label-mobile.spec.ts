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

async function openFixtureArticle(page: Page, entry: ReturnType<typeof entryWire>) {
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

async function expectUncutBar(page: Page, lastLabels: string[]) {
  await page.getByText('Fixture entry 1', { exact: true }).click();
  const actions = page.locator('app-reader-view .bar .nav button').filter({ visible: true });
  await expect(actions).toHaveCount(6);
  await settleAnimations(page.locator('html'));

  const boxes = await actions.evaluateAll((buttons) =>
    buttons.map((button) => {
      const { width, height, right } = button.getBoundingClientRect();
      return { label: button.getAttribute('aria-label'), width, height, right };
    }),
  );

  expect(boxes.slice(-lastLabels.length).map(({ label }) => label)).toEqual(lastLabels);
  for (const { label, width, height, right } of boxes) {
    expect.soft(width, `${label} width`).toBeCloseTo(44, 0);
    expect.soft(height, `${label} height`).toBeCloseTo(44, 0);
    expect.soft(right, `${label} right edge`).toBeLessThanOrEqual(375);
  }
}

for (const { name, isKept } of [
  { name: 'a kept', isKept: true },
  { name: 'an unmarked', isKept: false },
]) {
  test(`the full article bar of ${name} entry stays one uncut row on a phone (#3152)`, async ({
    page,
  }) => {
    await openFixtureArticle(page, entryWire({ id: 1, isKept }));
    await page.goto('/?subscription=1');

    await expectUncutBar(page, ['Labels', 'Keep', 'Favorite']);
  });
}

async function openAggregatorArticle(page: Page) {
  const entry = entryWire({ id: 1 });
  await openFixtureArticle(page, entry);
  await page.route(`**/api/entries/${entry.id}`, (route) => {
    const detail = entryDetailJson(entry, '<p>Feed body.</p>');
    const articleSite = { name: 'A blog', url: 'https://blog.test/', iconUrl: null };
    return route.fulfill({ json: { ...detail, entry: { ...detail.entry, articleSite } } });
  });
  await page.goto('/?subscription=1');
}

test('the bar of an article on another site trades Share for Find feeds on a phone (#3310)', async ({
  page,
}) => {
  await openAggregatorArticle(page);

  await expectUncutBar(page, ['Find feeds', 'Labels', 'Keep', 'Favorite']);
  await expect(page.locator('app-reader-view .corner-share')).toBeVisible();
});

test.describe('above the phone width', () => {
  test.use({ viewport: { width: 700, height: 667 } });

  test('that bar keeps Share beside Find feeds (#3310)', async ({ page }) => {
    await openAggregatorArticle(page);
    await page.getByText('Fixture entry 1', { exact: true }).click();

    const bar = page.locator('app-reader-view .bar .nav');
    await expect(bar.getByRole('button', { name: 'Find feeds' })).toBeVisible();
    await expect(bar.getByRole('button', { name: 'Share' })).toBeVisible();
  });
});
