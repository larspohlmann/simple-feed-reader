import { test, expect } from '@playwright/test';
import { aiConfig, offeredModel } from '../src/testing/ai-config-testing';
import {
  MODEL_IN_USE,
  pickModelToAdd,
  saveModelToAdd,
  stubAiPage,
  stubFillingConfiguration,
  stubOfferedModels,
} from './support/ai-models';

const LEFTOVER = aiConfig({ id: 2, name: 'Copy of acme' });

test('a configuration without a model stays unseen beside a model, and the next model fills it', async ({
  page,
}) => {
  const copies: string[] = [];
  await stubAiPage(page, [MODEL_IN_USE, LEFTOVER]);
  await stubOfferedModels(page, MODEL_IN_USE.id, [offeredModel('acme/chat-2')]);
  await stubFillingConfiguration(page, LEFTOVER);
  await page.route(
    (url) => url.pathname.endsWith('/duplicate'),
    (route) => {
      copies.push(route.request().url());
      return route.abort();
    },
  );
  await page.goto('/settings/ai');

  const block = page.locator('app-ai-provider-block');
  await expect(block.locator('app-ai-model-row')).toHaveCount(1);
  await expect(page.getByText('No model chosen yet')).toHaveCount(0);
  await expect(page.getByText('Copy of acme')).toHaveCount(0);
  await expect(block.locator('.add-model')).toBeVisible();

  await pickModelToAdd(page);
  await saveModelToAdd(page);

  await expect(block.locator('app-ai-model-row')).toHaveCount(2);
  await expect(page.getByText('No model chosen yet')).toHaveCount(0);
  expect(copies).toEqual([]);
});
