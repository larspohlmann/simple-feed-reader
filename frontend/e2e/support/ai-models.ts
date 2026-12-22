import type { Page } from '@playwright/test';
import type { AiConfig, AiModel } from '../../src/app/settings/ai/ai-settings.service';
import { offeredModel, usableAiConfig } from '../../src/testing/ai-config-testing';
import { stubAccountProfile, stubAuthToken } from './auth';

export const MODEL_IN_USE = usableAiConfig({ id: 1, model: 'acme/chat-1', active: true });

export const OFFERED_LLM = offeredModel('acme/chat-1');

export async function stubAiConfigs(page: Page, configs: readonly AiConfig[]): Promise<void> {
  const activeId = configs.find((config) => config.active)?.id ?? null;
  await page.route(
    (url) => url.pathname === '/api/me/ai',
    (route) => route.fulfill({ json: { configs, activeId, defaultMaxBatchSize: 50 } }),
  );
}

/** Settings → AI for a signed-in account that saved `configs`; its writes are the spec's to stub. */
export async function stubAiPage(page: Page, configs: readonly AiConfig[]): Promise<void> {
  await stubAuthToken(page);
  await stubAccountProfile(page, {});
  await stubAiConfigs(page, configs);
}

export async function stubOfferedModels(
  page: Page,
  configId: number,
  models: readonly AiModel[],
): Promise<{ readRequestCount: () => number }> {
  let requests = 0;
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${configId}/models`,
    (route) => {
      requests += 1;
      return route.fulfill({ json: { models } });
    },
  );
  return { readRequestCount: () => requests };
}

const ADDED_ID = 90;

/** Answers the calls that add OFFERED_LLM beside `source`: its model list, a copy, the copy's name and model. */
export async function stubAddingModel(page: Page, source: AiConfig): Promise<void> {
  const copy: AiConfig = { ...source, id: ADDED_ID, active: false, model: null, ready: false };
  await stubOfferedModels(page, source.id, [OFFERED_LLM]);
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${source.id}/duplicate`,
    (route) => route.fulfill({ status: 201, json: { ...copy, name: 'Copy' } }),
  );
  await stubFillingConfiguration(page, { ...copy, name: null });
}

/** Answers the calls that turn `unfinished` into OFFERED_LLM: its name and its model. */
export async function stubFillingConfiguration(page: Page, unfinished: AiConfig): Promise<void> {
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${unfinished.id}/name`,
    (route) => route.fulfill({ json: { ...unfinished, name: null } }),
  );
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${unfinished.id}/model`,
    (route) =>
      route.fulfill({ json: { ...unfinished, name: null, model: OFFERED_LLM.id, ready: true } }),
  );
}

/** Opens the only provider's picker and picks its first model, in any language. */
export async function pickModelToAdd(page: Page): Promise<void> {
  const block = page.locator('app-ai-provider-block');
  await block.locator('.add-model').click();
  await block.locator('app-searchable-select .trigger').click();
  await block.getByRole('option').first().click();
}

export async function saveModelToAdd(page: Page): Promise<void> {
  await page.locator('app-ai-provider-block .save-model button').click();
}
