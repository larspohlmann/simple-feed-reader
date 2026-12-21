import { expect, Locator, Page, test } from '@playwright/test';
import type { MagazineStyle } from '../src/app/core/preferences/magazine-style';
import type { EntryDto } from '../src/app/reader/models';
import { aSubscription } from '../src/testing/subscription-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { boxOf } from './support/geometry';
import { stubMagazine, TAGS } from './support/icon-rows';
import { inlineSvg } from './support/images';
import { entryWire, subscriptionsJson } from './support/reader';

const PHONE = { width: 390, height: 844 };
const SMALLEST_PHONE = { width: 320, height: 844 };
const DESKTOP = { width: 1280, height: 900 };

const WHITE_PICTURE = inlineSvg('#fff', 1200, 800);
const MISSING_PICTURE = 'https://fixtures.invalid/missing.jpg';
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
  theme?: 'classic' | 'graphite';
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

async function heightPerWidth(card: Locator): Promise<number> {
  const { width, height } = await boxOf(card);
  return height / width;
}

interface Area {
  x: number;
  y: number;
  width: number;
  height: number;
}

/** The part of the body its text and icons fill, clear of the round corners, where the page shows. */
async function textAreaOf(body: Locator): Promise<Area> {
  const { x, y, width, height } = await boxOf(body);
  const padding = await body.evaluate((element) => parseFloat(getComputedStyle(element).padding));
  return {
    x: x + padding,
    y: y + padding,
    width: width - 2 * padding,
    height: height - 2 * padding,
  };
}

async function shootWithout(page: Page, hidden: string, clip: Area): Promise<string> {
  const style = `app-entry-backdrop ${hidden} { visibility: hidden !important; }`;
  const picture = await page.screenshot({ clip, style, animations: 'disabled' });
  return picture.toString('base64');
}

function contrastOverBrightest(element: Locator, picture: string): Promise<number> {
  return element.evaluate(async (node, encoded) => {
    const image = new Image();
    image.src = `data:image/png;base64,${encoded}`;
    await image.decode();
    const canvas = document.createElement('canvas');
    canvas.width = image.width;
    canvas.height = image.height;
    const context = canvas.getContext('2d', { willReadFrequently: true })!;
    context.drawImage(image, 0, 0);

    const luminance = ([red, green, blue]: number[]): number => {
      const [linearRed, linearGreen, linearBlue] = [red, green, blue].map((channel) => {
        const share = channel / 255;
        return share <= 0.04045 ? share / 12.92 : ((share + 0.055) / 1.055) ** 2.4;
      });
      return 0.2126 * linearRed + 0.7152 * linearGreen + 0.0722 * linearBlue;
    };

    const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
    let brightest = [0, 0, 0];
    let behind = 0;
    for (let offset = 0; offset < data.length; offset += 4) {
      const pixel = [data[offset], data[offset + 1], data[offset + 2]];
      const light = luminance(pixel);
      if (light > behind) {
        brightest = pixel;
        behind = light;
      }
    }

    context.fillStyle = `rgb(${brightest.join(' ')})`;
    context.fillRect(0, 0, 1, 1);
    context.fillStyle = getComputedStyle(node).color;
    context.fillRect(0, 0, 1, 1);
    const text = luminance([...context.getImageData(0, 0, 1, 1).data]);
    return (Math.max(text, behind) + 0.05) / (Math.min(text, behind) + 0.05);
  }, picture);
}

test.describe('over a pure white picture', () => {
  test.use({ viewport: PHONE });

  const STEPS = [
    { mode: 'light', step: '0' },
    { mode: 'light', step: '-6' },
    { mode: 'dark', step: '0' },
    { mode: 'dark', step: '-3' },
  ];

  for (const theme of ['classic', 'graphite'] as const) {
    for (const { mode, step } of STEPS) {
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

        await expect
          .poll(() =>
            card.locator('.img').evaluate((image: HTMLImageElement) => image.naturalWidth),
          )
          .toBe(1200);

        const scrim = await shootWithout(
          page,
          '.body > *',
          await textAreaOf(card.locator('.body')),
        );
        const title = await contrastOverBrightest(card.locator('.title'), scrim);
        const when = await contrastOverBrightest(card.locator('.when'), scrim);
        const tick = await contrastOverBrightest(readTick.locator('app-icon'), scrim);
        expect(title, 'headline').toBeGreaterThanOrEqual(4.5);
        expect(when, 'time').toBeGreaterThanOrEqual(4.5);
        expect(tick, 'active read tick').toBeGreaterThanOrEqual(3);

        const label = card.locator('.pill .name');
        const glyph = card.locator('.pill app-tag-glyph app-icon');
        const behindLabel = await shootWithout(page, '.pill > *', await boxOf(label));
        const behindGlyph = await shootWithout(page, '.pill > *', await boxOf(glyph));
        const labelContrast = await contrastOverBrightest(label, behindLabel);
        const glyphContrast = await contrastOverBrightest(glyph, behindGlyph);
        expect(labelContrast, 'tag label').toBeGreaterThanOrEqual(4.5);
        expect(glyphContrast, 'tag glyph').toBeGreaterThanOrEqual(3);
      });
    }
  }
});

for (const { viewport, ratio } of [
  { viewport: PHONE, ratio: 1.25 },
  { viewport: DESKTOP, ratio: 0.667 },
]) {
  test(`is ${ratio} times as tall as wide at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    const card = await openBackdrop(page);

    const shape = await heightPerWidth(card);
    expect(Math.abs(shape - ratio)).toBeLessThanOrEqual(0.01);
  });
}

test('grows with a long headline in the largest text instead of clipping it', async ({ page }) => {
  await page.setViewportSize(SMALLEST_PHONE);
  const card = await openBackdrop(page, {
    entry: { title: LONGEST_HEADLINE },
    local: { 'sfr.textSize': '150' },
  });

  const cardBox = await boxOf(card);
  const bodyBox = await boxOf(card.locator('.body'));
  expect(bodyBox.y).toBeGreaterThanOrEqual(cardBox.y);
  expect(bodyBox.y + bodyBox.height).toBeLessThanOrEqual(cardBox.y + cardBox.height);
  expect(cardBox.height).toBeGreaterThan(1.25 * cardBox.width);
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

for (const viewport of [PHONE, { width: 1280, height: 900 }]) {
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
