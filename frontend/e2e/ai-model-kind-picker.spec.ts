import { test, expect } from '@playwright/test';
import type { AiModel } from '../src/app/settings/ai/ai-settings.service';
import { SCORING_RECOMMENDATION_CAPABILITIES } from '../src/testing/recommendation-capabilities';
import { MODEL_IN_USE, OFFERED_LLM, stubAiPage, stubOfferedModels } from './support/ai-models';

const SCORING_MODEL = {
  kind: 'scoring',
  capabilities: SCORING_RECOMMENDATION_CAPABILITIES,
} as const;

const MODELS: AiModel[] = [
  OFFERED_LLM,
  { ...SCORING_MODEL, id: 'acme/decider-1', family: 'decision' },
  { ...SCORING_MODEL, id: 'acme/reranker-1', family: 'reranker' },
];

test('the model picker asks for the kind first and lists only that kind', async ({ page }) => {
  await stubAiPage(page, [MODEL_IN_USE]);
  await stubOfferedModels(page, MODEL_IN_USE.id, MODELS);
  await page.goto('/settings/ai');

  const row = page.locator('app-ai-model-row');
  await row.getByRole('button', { name: 'Settings for acme/chat-1' }).click();
  await row.getByRole('button', { name: 'Change model' }).press('Enter');

  const picker = row.locator('.model-picker');
  await expect(picker).toBeFocused();
  await expect(picker).toHaveCSS('outline-style', 'none');

  const kinds = row.getByRole('group', { name: 'Model type' });
  await expect(kinds.getByRole('button', { name: 'LLM', exact: true })).toHaveAttribute(
    'aria-pressed',
    'true',
  );
  const select = row.locator('app-searchable-select');
  await select.locator('.trigger').click();
  await expect(select.getByRole('option')).toHaveText(['acme/chat-1']);
  await select.locator('.trigger').click();

  await kinds.getByRole('button', { name: 'Scoring model', exact: true }).click();

  await expect(row.locator('.scoring-hint')).toContainText('probability');
  await expect(row.locator('.scoring-hint')).toContainText('only ranks the articles of one run');
  await select.locator('.trigger').click();
  await expect(select.getByRole('option')).toHaveCount(2);
  await expect(select.getByRole('option')).toContainText([
    'acme/decider-1 · Decision model',
    'acme/reranker-1 · Reranker',
  ]);
});
