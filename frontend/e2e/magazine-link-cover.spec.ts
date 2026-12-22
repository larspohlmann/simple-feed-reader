import { expect, Locator, Page, test } from '@playwright/test';
import type { MagazineStyle } from '../src/app/core/preferences/magazine-style';
import type { LinkCardDto } from '../src/app/reader/link-card/link-card';
import type { EntryDto } from '../src/app/reader/models';
import { aLinkCard } from '../src/testing/entry-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { contrastOverBrightest, shootWithout, textAreaOf } from './support/contrast';
import type { ThemeName } from './support/first-line';
import { boxOf } from './support/geometry';
import {
  BRIGHTNESS_STEPS,
  expectGrown,
  expectPictureLoaded,
  heightPerWidth,
  MISSING_PICTURE,
  PHONE,
  SHAPES,
  SMALLEST_PHONE,
} from './support/picture-card';
import { stubMagazine } from './support/icon-rows';
import { inlineSvg } from './support/images';
import { entryWire } from './support/reader';

const WHITE_PICTURE = inlineSvg('#fff', 1200, 630);
const POST_TEXT = `${'A post that says a good deal about the page it shares. '.repeat(7)}The end.`;
const LONGEST_HEADLINE =
  'Internationalisation responsibilities notwithstanding, telecommunications infrastructures are changing again.';

const postsSharing = (card: Partial<LinkCardDto>): EntryDto[] =>
  Array.from({ length: 12 }, (_, index) =>
    entryWire({
      id: index + 1,
      titleDerived: true,
      excerpt: POST_TEXT,
      share: 'link',
      linkCards: [
        aLinkCard({ description: 'What it is about.', imageUrl: WHITE_PICTURE, ...card }),
      ],
    }),
  );

interface CoverView {
  card?: Partial<LinkCardDto>;
  theme?: ThemeName;
  magazineStyle?: MagazineStyle;
  local?: Record<string, string>;
}

async function openMagazine(page: Page, view: CoverView = {}): Promise<void> {
  const { card = {}, theme = 'graphite', magazineStyle = 'boxed', local } = view;
  await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.layout': 'magazine', ...local });
  await stubMagazine(page, postsSharing(card));
  await stubAccountProfile(page, { theme, magazineStyle });
  await page.goto('/');
}

async function openCover(page: Page, view: CoverView = {}): Promise<Locator> {
  await openMagazine(page, view);
  const cover = page.locator('app-link-cover').first();
  await cover.evaluate((element) => element.scrollIntoView({ block: 'center' }));
  await page.evaluate(() => document.fonts.ready);
  return cover;
}

test.describe('over a pure white picture', () => {
  test.use({ viewport: PHONE });

  for (const theme of ['classic', 'graphite'] as const) {
    for (const { mode, step, readable } of BRIGHTNESS_STEPS) {
      test(`${theme} keeps the text readable in ${mode} at brightness ${step}`, async ({
        page,
      }) => {
        const cover = await openCover(page, {
          theme,
          local: { 'sfr.theme': mode, [`sfr.brightness.${mode}`]: step },
        });
        await expect(page.locator('html')).toHaveAttribute('data-brightness', step);
        await expectPictureLoaded(cover.locator('img'), 1200);

        const scrim = await shootWithout(
          page,
          'app-link-cover .body > *',
          await textAreaOf(cover.locator('.body')),
        );
        for (const part of ['small', 'strong', '.description']) {
          const contrast = await contrastOverBrightest(cover.locator(part), scrim);
          expect(contrast, part).toBeGreaterThanOrEqual(readable);
        }
      });
    }
  }
});

test('keeps the whole text of the post above the picture', async ({ page }) => {
  await page.setViewportSize(PHONE);
  const cover = await openCover(page);

  const block = page.locator('app-entry-link').filter({ has: page.locator('app-link-cover') });
  const text = block.first().locator('.title');
  await expect(text).toHaveText(POST_TEXT);
  expect(await text.evaluate((node) => node.scrollHeight - node.clientHeight)).toBeLessThanOrEqual(
    1,
  );
  const textBox = await boxOf(text);
  expect(textBox.y + textBox.height).toBeLessThanOrEqual((await boxOf(cover)).y);
});

for (const { viewport, ratio } of SHAPES) {
  test(`is ${ratio} times as tall as wide at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    const shape = await heightPerWidth(await openCover(page));

    expect(Math.abs(shape - ratio)).toBeLessThanOrEqual(0.01);
  });
}

test('grows with a long headline in the largest text instead of clipping it', async ({ page }) => {
  await page.setViewportSize(SMALLEST_PHONE);
  const cover = await openCover(page, {
    card: { title: LONGEST_HEADLINE, description: 'What it is about. '.repeat(12) },
    local: { 'sfr.textSize': '150' },
  });

  await expectGrown(cover);
  const buttonBox = await boxOf(cover.locator('button.open-in-reader'));
  const siteBox = await boxOf(cover.locator('small'));
  expect(siteBox.y).toBeGreaterThanOrEqual(buttonBox.y + buttonBox.height);
});

test('shows the plain card when the picture fails to load', async ({ page }) => {
  await page.setViewportSize(PHONE);
  await page.route(MISSING_PICTURE, (route) => route.fulfill({ status: 404 }));
  await page.route('**/api/image-proxy**', (route) => route.fulfill({ status: 404 }));
  await openMagazine(page, { card: { imageUrl: MISSING_PICTURE } });

  await expect(page.locator('app-entry-link app-link-card strong').first()).toBeVisible();
  const slots = page.locator('.magazine-slot');
  await expect(slots.nth(5)).toBeVisible();
  await expect(slots.first().locator('app-link-cover')).toHaveCount(0);
});

test('is round in the boxed magazine, and square and as wide as the rules in airy', async ({
  page,
}) => {
  await page.setViewportSize(PHONE);
  const radiusOf = (cover: Locator): Promise<string> =>
    cover.locator('a').evaluate((link) => getComputedStyle(link).borderRadius);

  expect(parseFloat(await radiusOf(await openCover(page)))).toBeGreaterThan(0);

  await page.unrouteAll();
  const cover = await openCover(page, { magazineStyle: 'airy' });
  await expect(page.locator('.rows.magazine')).toHaveClass(/airy/);
  expect(await radiusOf(cover)).toBe('0px');
  const slot = page.locator('.magazine-slot').filter({ has: page.locator('app-link-cover') });
  const coverBox = await boxOf(cover);
  const slotBox = await boxOf(slot.first());
  expect(coverBox.x).toBeCloseTo(slotBox.x, 0);
  expect(coverBox.width).toBeCloseTo(slotBox.width, 0);
});
