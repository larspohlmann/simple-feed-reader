import { expect, Page, test } from '@playwright/test';
import type { EntryDto } from '../src/app/reader/models';
import { aLinkCard } from '../src/testing/entry-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { measureToken } from './support/first-line';
import { stubMagazine } from './support/icon-rows';
import { inlineSvg } from './support/images';
import { DESKTOP, PHONE } from './support/picture-card';
import { entryWire } from './support/reader';
import { fontSizeOf, linesAtSize, linesOf } from './support/title-fit';

const LONG_TITLE =
  "Pakistan shuts Al Jazeera's Islamabad bureau after taking issue with separatist attack coverage";
/** LONG_TITLE without a word: a backdrop takes no headline of more than 90 characters. */
const LONG_BACKDROP_TITLE = LONG_TITLE.replace('separatist ', '');
const SHORT_TITLE = 'Fire in Brazil';
const PICTURE = inlineSvg('#456', 1200, 800);

type EntryWithTitle = (title: string) => Partial<EntryDto>;

/** Wide enough for a hero and too narrow for a backdrop. */
const heroEntry: EntryWithTitle = (title) => ({
  title,
  imageUrl: PICTURE,
  imageWidth: 600,
  imageHeight: 400,
});

const backdropEntry: EntryWithTitle = (title) => ({
  title,
  imageUrl: PICTURE,
  imageWidth: 1200,
  imageHeight: 800,
});

const linkShare: EntryWithTitle = (title) => ({
  titleDerived: true,
  share: 'link',
  linkCards: [aLinkCard({ title, imageUrl: PICTURE })],
});

const BIG_CARDS = [
  { name: 'hero', entry: heroEntry, title: 'app-entry-hero .title', longText: LONG_TITLE },
  {
    name: 'backdrop',
    entry: backdropEntry,
    title: 'app-entry-backdrop .title',
    longText: LONG_BACKDROP_TITLE,
  },
  { name: 'link cover', entry: linkShare, title: 'app-link-cover strong', longText: LONG_TITLE },
];

async function openMagazine(page: Page, entry: Partial<EntryDto>): Promise<void> {
  await presetLocalStorage(page, {
    'sfr.theme': 'light',
    'sfr.layout': 'magazine',
    'sfr.textSize': '120',
  });
  const entries = Array.from({ length: 20 }, (_, index) => entryWire({ id: index + 1, ...entry }));
  await stubMagazine(page, entries);
  await stubAccountProfile(page, { magazineStyle: 'boxed' });
  await page.goto('/');
  await expect(page.locator('.magazine-slot').first()).toBeVisible();
  await page.evaluate(() => document.fonts.ready);
}

test.describe('the titles of the biggest cards (#3287)', () => {
  test.use({ viewport: PHONE });

  for (const { name, entry, title, longText } of BIG_CARDS) {
    test(`a long one on a ${name} shrinks to the smallest size, uncut`, async ({ page }) => {
      await openMagazine(page, entry(longText));
      const long = page.locator(title).first();
      await expect(long).toHaveText(longText);
      const smallest = await measureToken(long, 'var(--fs-title-sm)');

      expect(await linesAtSize(long, 'var(--fs-title)')).toBeGreaterThan(3);
      await expect.poll(() => fontSizeOf(long)).toBeCloseTo(smallest, 1);
      expect(await linesOf(long)).toBeLessThan(await linesAtSize(long, 'var(--fs-xl)'));
      expect(
        await long.evaluate((element) => ({
          x: element.scrollWidth - element.clientWidth,
          y: element.scrollHeight - element.clientHeight,
        })),
      ).toEqual({ x: 0, y: 0 });
    });

    test(`a short one on a ${name} keeps the biggest size`, async ({ page }) => {
      await openMagazine(page, entry(SHORT_TITLE));
      const short = page.locator(title).first();
      await expect(short).toHaveText(SHORT_TITLE);

      expect(await fontSizeOf(short)).toBeCloseTo(await measureToken(short, 'var(--fs-xl)'), 1);
    });
  }

  test('a shrunk one on a hero gets the biggest size back on a wider screen', async ({ page }) => {
    // The wide layout loads a font, which has the title judged again whatever the resize does.
    await page.addInitScript(() =>
      document.fonts.addEventListener('loadingdone', (event) => event.stopImmediatePropagation()),
    );
    await openMagazine(page, heroEntry(LONG_TITLE));
    const title = page.locator('app-entry-hero .title').first();
    const biggest = await measureToken(title, 'var(--fs-xl)');
    await expect.poll(() => fontSizeOf(title)).toBeLessThan(biggest);

    await page.setViewportSize(DESKTOP);

    await expect.poll(() => fontSizeOf(title)).toBeCloseTo(biggest, 1);
  });

  test('a long one on a split or thumb card does not shrink', async ({ page }) => {
    await openMagazine(page, heroEntry(LONG_TITLE));

    for (const card of ['app-entry-split', 'app-entry-thumb']) {
      const title = page.locator(card).first().locator('.title');
      await expect(title).toHaveText(LONG_TITLE);
      const expected = await measureToken(title, 'var(--fs-base)');
      expect(await fontSizeOf(title), card).toBeCloseTo(expected, 1);
    }
  });
});
