import { test, expect, Locator, Page } from '@playwright/test';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { stubMagazine } from './support/icon-rows';
import { entryWire } from './support/reader';

const LONG_EXCERPT = 'A summary long enough to carry a pull quote. '.repeat(8);

/** The planner opens on a kicker and a quote; the entry without an excerpt becomes a compact. */
const ENTRIES = [LONG_EXCERPT, LONG_EXCERPT, LONG_EXCERPT, ''].map((excerpt, index) =>
  entryWire({ id: 9301 + index, title: `Hover fixture ${index + 1}`, excerpt }),
);

async function openAiryMagazine(page: Page): Promise<void> {
  await presetLocalStorage(page, { 'sfr.layout': 'magazine' });
  await stubMagazine(page, ENTRIES);
  await stubAccountProfile(page, { magazineStyle: 'airy' });
  await page.goto('/');
  await expect(page.locator('.rows.magazine')).toHaveClass(/airy/);
}

const expectUnderline = (text: Locator, line: 'underline' | 'none') =>
  expect(text).toHaveCSS('text-decoration-line', line);

for (const [block, opener] of [
  ['app-entry-kicker', '.title'],
  ['app-entry-compact', '.title'],
  ['app-entry-quote', '.pull'],
] as const) {
  test(`${block} underlines its text only where a click opens the article (#3272)`, async ({
    page,
  }) => {
    await openAiryMagazine(page);
    const card = page.locator(block).first();
    const text = card.locator(opener);

    await text.hover();
    await expectUnderline(text, 'underline');

    await card.locator('a.source').hover();
    await expectUnderline(text, 'none');

    await card.locator('.when').hover();
    await expectUnderline(text, 'underline');

    await card.locator('app-entry-actions button').last().hover();
    await expectUnderline(text, 'none');
  });
}
