import { expect, Page, test } from '@playwright/test';
import { aiConfig, usableAiConfig } from '../src/testing/ai-config-testing';
import { OFFERED_LLM, stubAiPage } from './support/ai-models';

const API_KEY = 'first-setup-test-key';
const OPENROUTER = { id: 1, baseUrl: 'https://openrouter.ai/api/v1', apiKeyHint: '-key' };

/** Answers the add and the choice of its model, and records the body of every add. */
async function stubSetup(page: Page): Promise<unknown[]> {
  const addBodies: unknown[] = [];
  await page.route(
    (url) => url.pathname === '/api/me/ai/configs',
    (route) => {
      addBodies.push(route.request().postDataJSON());
      return route.fulfill({
        status: 201,
        json: { ...aiConfig(OPENROUTER), models: [OFFERED_LLM] },
      });
    },
  );
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${OPENROUTER.id}/model`,
    (route) => {
      const { model } = route.request().postDataJSON();
      return route.fulfill({ json: usableAiConfig({ ...OPENROUTER, model, active: true }) });
    },
  );
  return addBodies;
}

test('a new account gets from "AI is off" to "AI is on"', async ({ page }) => {
  const requestedUrls: string[] = [];
  page.on('request', (request) => requestedUrls.push(request.url()));
  await stubAiPage(page, []);
  const addBodies = await stubSetup(page);
  await page.goto('/settings/ai');
  const status = page.locator('app-ai-status');

  await expect(status).toContainText('AI is off');
  await status.getByRole('button', { name: 'Connect a provider' }).click();

  const guide = page.locator('app-ai-setup-guide');
  await guide.getByRole('combobox').selectOption({ label: 'OpenRouter' });
  await guide.locator('input[type=password]').fill(API_KEY);
  await guide.getByRole('button', { name: 'Connect', exact: true }).click();

  await guide.locator('app-searchable-select .trigger').click();
  await guide.getByRole('option', { name: OFFERED_LLM.id }).click();
  await guide.getByRole('button', { name: 'Use this model' }).click();

  await expect(status).toContainText('AI is on');
  await expect(status).toContainText(`Using ${OFFERED_LLM.id} from OpenRouter.`);
  await expect(guide).toHaveCount(0);
  expect(addBodies).toEqual([{ name: null, baseUrl: OPENROUTER.baseUrl, apiKey: API_KEY }]);
  expect(requestedUrls.filter((url) => url.includes(API_KEY))).toEqual([]);
  expect(page.url()).not.toContain(API_KEY);
});
