import { expect, test } from '@playwright/test';
import {
  MODEL_IN_USE,
  pickModelToAdd,
  saveModelToAdd,
  stubAddingModel,
  stubAiPage,
} from './support/ai-models';
import { DESKTOP, PHONE } from './support/first-line';
import { boxOf } from './support/geometry';

/** A Keep button that is on screen takes the focus without a scroll, whatever hides the sentence beside it. */
const BLOCK_TOP_BEHIND_BAR = 20;

for (const viewport of [DESKTOP, PHONE]) {
  test(`the added banner stands clear of the top bar at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await stubAiPage(page, [MODEL_IN_USE]);
    await stubAddingModel(page, MODEL_IN_USE);
    await page.goto('/settings/ai');
    await pickModelToAdd(page);

    // The banner opens where the block starts.
    const block = page.locator('app-ai-provider-block');
    await block.evaluate(
      (element, top) => window.scrollBy(0, element.getBoundingClientRect().top - top),
      BLOCK_TOP_BEHIND_BAR,
    );
    const topBar = await boxOf(page.locator('app-settings-shell .bar'));
    expect((await boxOf(block)).y).toBeLessThan(topBar.y + topBar.height);
    await saveModelToAdd(page);

    await expect(page.getByRole('button', { name: 'Keep', exact: true })).toBeFocused();
    const banner = await boxOf(page.locator('.added'));
    expect(Math.round(banner.y)).toBeGreaterThanOrEqual(topBar.y + topBar.height);
    expect(banner.y + banner.height).toBeLessThanOrEqual(viewport.height);
  });
}
