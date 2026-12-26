import { expect, Locator, Page, test } from '@playwright/test';
import type { EntryDto } from '../src/app/reader/models';
import { aLinkCard } from '../src/testing/entry-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { measureToken } from './support/first-line';
import { stubMagazine } from './support/icon-rows';
import { inlineSvg } from './support/images';
import { PHONE } from './support/picture-card';
import { entryWire } from './support/reader';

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

const fontSizeOf = (title: Locator): Promise<number> =>
  title.evaluate((element) => parseFloat(getComputedStyle(element).fontSize));

const linesOf = (title: Locator): Promise<number> =>
  title.evaluate((element) =>
    Math.round(element.clientHeight / parseFloat(getComputedStyle(element).lineHeight)),
  );

const linesAtBiggestSize = (title: Locator): Promise<number> =>
  title.evaluate((element) => {
    const full = element.cloneNode(true) as HTMLElement;
    full.style.fontSize = 'var(--fs-xl)';
    element.after(full);
    const lines = Math.round(full.clientHeight / parseFloat(getComputedStyle(full).lineHeight));
    full.remove();
    return lines;
  });

test.describe('the titles of the biggest cards (#3287)', () => {
  test.use({ viewport: PHONE });

  for (const { name, entry, title, longText } of BIG_CARDS) {
    test(`a long one on a ${name} shrinks, uncut`, async ({ page }) => {
      await openMagazine(page, entry(longText));
      const long = page.locator(title).first();
      await expect(long).toHaveText(longText);
      const biggest = await measureToken(long, 'var(--fs-xl)');

      await expect.poll(() => fontSizeOf(long)).toBeLessThan(biggest);
      expect(await linesOf(long)).toBeLessThan(await linesAtBiggestSize(long));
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
