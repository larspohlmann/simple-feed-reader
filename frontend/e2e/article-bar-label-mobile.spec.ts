import { expect, test } from '@playwright/test';
import { settleAnimations } from './support/animations';
import { entryWire, linkedPageJson, stubOneArticle, stubOneFeedReader } from './support/reader';

test.use({ viewport: { width: 375, height: 667 }, hasTouch: true, isMobile: true });

for (const { name, isKept } of [
  { name: 'a kept', isKept: true },
  { name: 'an unmarked', isKept: false },
]) {
  test(`the full article bar of ${name} entry stays one uncut row on a phone (#3152)`, async ({
    page,
  }) => {
    const entry = entryWire({ id: 1, isKept });
    await stubOneFeedReader(page, 'Fixture feed');
    await stubOneArticle(page, entry, '<p>Feed body.</p>');
    await page.route('**/api/entries/*/reader', (route) =>
      route.fulfill({ json: linkedPageJson('https://news.test/1') }),
    );
    await page.route(
      (url) => url.pathname === '/api/entries',
      (route) => route.fulfill({ json: { entries: [entry], nextCursor: null } }),
    );
    await page.goto('/?subscription=1');
    await page.getByText('Fixture entry 1', { exact: true }).click();
    const actions = page.locator('app-reader-view .bar .nav button');
    await expect(actions).toHaveCount(6);
    await settleAnimations(page.locator('html'));

    const boxes = await actions.evaluateAll((buttons) =>
      buttons.map((button) => {
        const { width, height, right } = button.getBoundingClientRect();
        return { label: button.getAttribute('aria-label'), width, height, right };
      }),
    );

    expect(boxes.slice(-3).map(({ label }) => label)).toEqual(['Labels', 'Keep', 'Favorite']);
    for (const { label, width, height, right } of boxes) {
      expect.soft(width, `${label} width`).toBeCloseTo(44, 0);
      expect.soft(height, `${label} height`).toBeCloseTo(44, 0);
      expect.soft(right, `${label} right edge`).toBeLessThanOrEqual(375);
    }
  });
}
