import { test, expect } from '@playwright/test';
import { aiConfig } from '../src/testing/ai-config-testing';
import { OFFERED_LLM, stubAiPage, stubOfferedModels } from './support/ai-models';

const WITHOUT_MODEL = aiConfig({ id: 1 });

test('a provider without a model opens on the second step by itself', async ({ page }) => {
  await stubAiPage(page, [WITHOUT_MODEL]);
  const { readRequestCount } = await stubOfferedModels(page, WITHOUT_MODEL.id, [OFFERED_LLM]);
  await page.goto('/settings/ai');

  const guide = page.locator('app-ai-setup-guide');
  await expect(guide.locator('[aria-current=step] .step-label')).toHaveText('Model');
  await expect(guide.locator('app-searchable-select')).toBeVisible();
  expect(readRequestCount()).toBe(1);

  await guide.getByRole('button', { name: 'Not now' }).click();

  await expect(page.getByText('No model chosen yet', { exact: true })).toBeVisible();
  await expect(guide).toHaveCount(0);
  expect(readRequestCount()).toBe(1);
});
