import { expect, Locator } from '@playwright/test';
import { boxOf } from './geometry';

export const PHONE = { width: 390, height: 844 };
export const SMALLEST_PHONE = { width: 320, height: 844 };
export const DESKTOP = { width: 1280, height: 900 };

export const MISSING_PICTURE = 'https://fixtures.invalid/missing.jpg';

// The darkest step eases the contrast on purpose, as it does for the text on the page.
export const BRIGHTNESS_STEPS = [
  { mode: 'light', step: '0', readable: 4.5, visible: 3 },
  { mode: 'light', step: '-6', readable: 2.25, visible: 1.75 },
  { mode: 'dark', step: '0', readable: 4.5, visible: 3 },
  { mode: 'dark', step: '-3', readable: 2.5, visible: 2 },
];

export const SHAPES = [
  { viewport: PHONE, ratio: 1.25 },
  { viewport: DESKTOP, ratio: 0.667 },
];

export async function heightPerWidth(card: Locator): Promise<number> {
  const { width, height } = await boxOf(card);
  return height / width;
}

export async function expectPictureLoaded(image: Locator, width: number): Promise<void> {
  await expect
    .poll(() => image.evaluate((node: HTMLImageElement) => node.naturalWidth))
    .toBe(width);
}

/** Taller than its usual shape, with the whole body inside. */
export async function expectGrown(card: Locator): Promise<void> {
  const cardBox = await boxOf(card);
  const bodyBox = await boxOf(card.locator('.body'));
  expect(bodyBox.y).toBeGreaterThanOrEqual(cardBox.y);
  expect(bodyBox.y + bodyBox.height).toBeLessThanOrEqual(cardBox.y + cardBox.height + 1);
  expect(cardBox.height).toBeGreaterThan(1.25 * cardBox.width);
}
