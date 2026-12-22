import { test, expect } from '@playwright/test';
import { aiConfig } from '../src/testing/ai-config-testing';
import { OFFERED_LLM, stubAiPage, stubOfferedModels } from './support/ai-models';
import { DESKTOP, expectNear, PHONE } from './support/first-line';
import { rightEdge } from './support/geometry';

const WITHOUT_MODEL = aiConfig({ id: 1 });

test('a provider without a model opens on the second step by itself', async ({ page }) => {
  await stubAiPage(page, [WITHOUT_MODEL]);
  const { readRequestCount } = await stubOfferedModels(page, WITHOUT_MODEL.id, [OFFERED_LLM]);
  await page.goto('/settings/ai');

  const guide = page.locator('app-ai-setup-guide');
  const step = guide.locator('[aria-current=step]');
  await expect(step.locator('.step-label')).toHaveText('Model');
  await expect(step).toBeFocused();
  await expect(step).toHaveCSS('outline-style', 'none');
  await expect(guide.locator('app-searchable-select')).toBeVisible();
  expect(readRequestCount()).toBe(1);

  await guide.getByRole('button', { name: 'Not now' }).click();

  await expect(page.getByText('No model chosen yet', { exact: true })).toBeVisible();
  await expect(guide).toHaveCount(0);
  const status = page.locator('app-ai-status [role=status]');
  await expect(status).toBeFocused();
  await expect(status).toHaveCSS('outline-style', 'none');
  expect(readRequestCount()).toBe(1);
});

for (const viewport of [DESKTOP, PHONE]) {
  test(`the unfinished row's buttons end where the status button does at ${viewport.width}px`, async ({
    page,
  }) => {
    await page.setViewportSize(viewport);
    await stubAiPage(page, [WITHOUT_MODEL]);
    await stubOfferedModels(page, WITHOUT_MODEL.id, [OFFERED_LLM]);
    await page.goto('/settings/ai');
    await page.getByRole('button', { name: 'Not now' }).click();

    const statusButton = page.locator('app-ai-status').getByRole('button');
    const removeButton = page.getByRole('button', { name: 'Remove', exact: true });
    expectNear(await rightEdge(removeButton), await rightEdge(statusButton), 'right edge');
  });
}
