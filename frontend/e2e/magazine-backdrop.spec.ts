import { expect, Locator, Page, test } from '@playwright/test';
import type { MagazineStyle } from '../src/app/core/preferences/magazine-style';
import type { EntryDto } from '../src/app/reader/models';
import { aSubscription } from '../src/testing/subscription-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { contrastOverBrightest, shootWithout, textAreaOf } from './support/contrast';
import type { ThemeName } from './support/first-line';
import { boxOf } from './support/geometry';
import {
  BRIGHTNESS_STEPS,
  DESKTOP,
  expectGrown,
  expectPictureLoaded,
  heightPerWidth,
  MISSING_PICTURE,
  PHONE,
  SHAPES,
} from './support/picture-card';
import { stubMagazine, TAGS } from './support/icon-rows';
import { inlineSvg } from './support/images';
import { entryWire, subscriptionsJson } from './support/reader';

const WHITE_PICTURE = inlineSvg('#fff', 1200, 800);
/** Narrow enough that the headline outgrows the card at its smallest size (#3287). */
const FOLDED_PHONE = { width: 280, height: 844 };
const LONGEST_HEADLINE =
  'Internationalisation responsibilities notwithstanding, telecommunications infrastructures.';

const SOURCES = ['Heise', 'Tagesschau', 'Der Spiegel', 'Golem', 'Taz'].map((title, index) =>
  aSubscription({ id: index + 1, title, tags: index === 0 ? [] : [TAGS[0]] }),
);

const entriesWith = (overrides: Partial<EntryDto> = {}): EntryDto[] =>
  Array.from({ length: 40 }, (_, index) => {
    const source = SOURCES[index % SOURCES.length];
    return entryWire({
      id: index + 1,
      source: source.title,
      subscriptionId: source.id,
      imageUrl: WHITE_PICTURE,
      imageWidth: 1200,
      imageHeight: 800,
      ...overrides,
    });
  });

interface CardView {
  entry?: Partial<EntryDto>;
  theme?: ThemeName;
  magazineStyle?: MagazineStyle;
  local?: Record<string, string>;
}

async function openBackdrop(page: Page, view: CardView = {}): Promise<Locator> {
  const { entry, theme = 'graphite', magazineStyle = 'boxed', local } = view;
  await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.layout': 'magazine', ...local });
  await stubMagazine(page, entriesWith(entry), { tags: TAGS });
  await page.route(/\/api\/subscriptions(?:[?#]|$)/, (route) =>
    route.fulfill({ json: subscriptionsJson(SOURCES) }),
  );
  await stubAccountProfile(page, { theme, magazineStyle });
  await page.goto('/');
  const card = page
    .locator('app-entry-backdrop')
    .filter({ has: page.locator('.pill') })
    .first()
    .locator('.backdrop');
  await card.evaluate((element) => element.scrollIntoView({ block: 'center' }));
  await page.evaluate(() => document.fonts.ready);
  return card;
}

test.describe('over a pure white picture', () => {
  test.use({ viewport: PHONE });

  for (const theme of ['classic', 'graphite'] as const) {
    for (const { mode, step, readable, visible } of BRIGHTNESS_STEPS) {
      test(`${theme} keeps the text readable in ${mode} at brightness ${step}`, async ({
        page,
      }) => {
        const card = await openBackdrop(page, {
          theme,
          entry: { isViewed: true },
          local: { 'sfr.theme': mode, [`sfr.brightness.${mode}`]: step },
        });
        const root = page.locator('html');
        if (theme === 'classic') await expect(root).toHaveAttribute('data-theme-name', 'classic');
        else await expect(root).not.toHaveAttribute('data-theme-name');
        await expect(root).toHaveAttribute('data-theme', mode);
        await expect(root).toHaveAttribute('data-brightness', step);
        const readTick = card.getByRole('button', { name: 'Toggle read' });
        await expect(readTick).toHaveAttribute('aria-pressed', 'true');

        await expectPictureLoaded(card.locator('.img'), 1200);

        const scrim = await shootWithout(
          page,
          'app-entry-backdrop .body > *',
          await textAreaOf(card.locator('.body')),
        );
        const title = await contrastOverBrightest(card.locator('.title'), scrim);
        const time = card.locator('.when');
        const when = await contrastOverBrightest(time, scrim);
        const plainColour = await time.evaluate((element) => getComputedStyle(element).color);
        await time.evaluate((element) => element.classList.add('rising'));
        await expect(time).not.toHaveCSS('color', plainColour);
        const risingWhen = await contrastOverBrightest(time, scrim);
        const tick = await contrastOverBrightest(readTick.locator('app-icon'), scrim);
        expect(title, 'headline').toBeGreaterThanOrEqual(readable);
        expect(when, 'time').toBeGreaterThanOrEqual(readable);
        expect(risingWhen, 'time of a rising post').toBeGreaterThanOrEqual(readable);
        expect(tick, 'active read tick').toBeGreaterThanOrEqual(visible);

        const label = card.locator('.pill .name');
        const glyph = card.locator('.pill app-tag-glyph app-icon');
        const behindLabel = await shootWithout(
          page,
          'app-entry-backdrop .pill > *',
          await boxOf(label),
        );
        const behindGlyph = await shootWithout(
          page,
          'app-entry-backdrop .pill > *',
          await boxOf(glyph),
        );
        const labelContrast = await contrastOverBrightest(label, behindLabel);
        const glyphContrast = await contrastOverBrightest(glyph, behindGlyph);
        expect(labelContrast, 'tag label').toBeGreaterThanOrEqual(readable);
        expect(glyphContrast, 'tag glyph').toBeGreaterThanOrEqual(visible);
      });
    }
  }
});

for (const { viewport, ratio } of SHAPES) {
  test(`is ${ratio} times as tall as wide at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    const card = await openBackdrop(page);

    const shape = await heightPerWidth(card);
    expect(Math.abs(shape - ratio)).toBeLessThanOrEqual(0.01);
  });
}

test('grows with a long headline in the largest text instead of clipping it', async ({ page }) => {
  await page.setViewportSize(FOLDED_PHONE);
  const card = await openBackdrop(page, {
    entry: { title: LONGEST_HEADLINE },
    local: { 'sfr.textSize': '150' },
  });

  await expectGrown(card);
});

test('shrinks to its text when the picture fails to load', async ({ page }) => {
  await page.setViewportSize(PHONE);
  await page.route(MISSING_PICTURE, (route) => route.fulfill({ status: 404 }));
  const card = await openBackdrop(page, { entry: { imageUrl: MISSING_PICTURE } });

  await expect(card.locator('.img')).toHaveCount(0);
  await expect(card.locator('.title')).toBeVisible();
  expect(await heightPerWidth(card)).toBeLessThan(1);
});

test('keeps the round corners of a card in the boxed magazine', async ({ page }) => {
  const card = await openBackdrop(page, { magazineStyle: 'boxed' });
  await expect(page.locator('.rows.magazine')).not.toHaveClass(/airy/);

  const radius = await card.evaluate((element) => getComputedStyle(element).borderRadius);
  expect(parseFloat(radius)).toBeGreaterThan(0);
});

for (const viewport of [PHONE, DESKTOP]) {
  test(`is square and as wide as the rules in the airy magazine at ${viewport.width}px`, async ({
    page,
  }) => {
    await page.setViewportSize(viewport);
    const card = await openBackdrop(page, { magazineStyle: 'airy' });
    await expect(page.locator('.rows.magazine')).toHaveClass(/airy/);

    expect(await card.evaluate((element) => getComputedStyle(element).borderRadius)).toBe('0px');
    const slot = page.locator('.magazine-slot').filter({ has: page.locator('app-entry-backdrop') });
    const cardBox = await boxOf(card);
    const slotBox = await boxOf(slot.first());
    expect(cardBox.x).toBeCloseTo(slotBox.x, 0);
    expect(cardBox.width).toBeCloseTo(slotBox.width, 0);

    const next = page.locator('.magazine-slot:has(app-entry-backdrop) + .magazine-slot');
    for (const inner of [slot.first(), next.first()].map((row) => row.locator('.row-slot-inner'))) {
      await expect(inner).toHaveCSS('border-top-width', '0px');
      await expect(inner).toHaveCSS('padding-top', '0px');
    }
  });
}
