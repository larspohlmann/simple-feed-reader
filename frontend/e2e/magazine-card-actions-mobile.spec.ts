import { expect, test } from '@playwright/test';
import { settleAnimations } from './support/animations';
import { presetLocalStorage } from './support/auth';
import { stubMagazine } from './support/icon-rows';
import { entryWire } from './support/reader';

const EPISODE = {
  url: 'https://fixtures.invalid/episode.mp3',
  mimeType: 'audio/mpeg',
  durationInSeconds: 3757,
};

test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

for (const { name, attachments, textSize, buttonCount } of [
  { name: 'an unmarked article', attachments: [], textSize: 100, buttonCount: 5 },
  { name: 'an episode in the largest text', attachments: [EPISODE], textSize: 150, buttonCount: 7 },
]) {
  test(`the action buttons of ${name} stay in its card and apart (#3215)`, async ({ page }) => {
    await presetLocalStorage(page, {
      'sfr.layout': 'magazine',
      'sfr.textSize': String(textSize),
    });
    await stubMagazine(page, [entryWire({ id: 1, attachments })]);
    await page.goto('/?subscription=1');
    const card = page.locator('app-magazine-block article').first();
    const buttons = card.locator('app-entry-actions button');
    await expect(buttons).toHaveCount(buttonCount);
    await expect(card.getByRole('button', { name: 'Labels', exact: true })).toBeVisible();
    await settleAnimations(page.locator('html'));

    const { left, right } = await card.evaluate((element) => element.getBoundingClientRect());
    const boxes = await buttons.evaluateAll((elements) =>
      elements.map((element) => {
        const box = element.getBoundingClientRect();
        return {
          label: element.getAttribute('aria-label'),
          left: box.left,
          right: box.right,
          top: box.top,
          bottom: box.bottom,
        };
      }),
    );

    for (const box of boxes) {
      expect.soft(box.left, `${box.label} left edge`).toBeGreaterThanOrEqual(left);
      expect.soft(box.right, `${box.label} right edge`).toBeLessThanOrEqual(right);
    }
    const overlaps = boxes.flatMap((box, index) =>
      boxes
        .slice(index + 1)
        .filter(
          (other) =>
            Math.min(box.right, other.right) - Math.max(box.left, other.left) > 0.5 &&
            Math.min(box.bottom, other.bottom) - Math.max(box.top, other.top) > 0.5,
        )
        .map((other) => `${box.label} over ${other.label}`),
    );
    expect(overlaps).toEqual([]);
  });
}
