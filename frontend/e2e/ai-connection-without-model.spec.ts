import { test, expect } from '@playwright/test';
import { signInAsAdmin } from './support/auth';

/** Stubbed connection and model list, so the spec owns every value it asserts on. */
const CAPABILITIES = { reasons: true, prompt: true, profile: 'own', tuningFields: [] };

const CONFIG = {
  id: 1,
  name: 'Stubbed provider',
  baseUrl: 'https://stubbed.example.test/v1',
  apiKeyHint: '9876',
  model: null,
  kind: 'llm',
  ready: false,
  active: false,
  suppressReasoning: true,
  suppressionRefused: false,
  batchConcurrency: 1,
  slowModel: false,
  maxBatchSize: null,
  capabilities: CAPABILITIES,
};

test('a connection without a model opens on its model picker by itself', async ({ page }) => {
  let modelRequests = 0;
  await page.route(
    (url) => url.pathname === '/api/me/ai',
    (route) =>
      route.fulfill({
        status: 200,
        json: { configs: [CONFIG], activeId: null, defaultMaxBatchSize: 50 },
      }),
  );
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${CONFIG.id}/models`,
    (route) => {
      modelRequests += 1;
      return route.fulfill({
        status: 200,
        json: {
          models: [{ id: 'acme/chat-1', kind: 'llm', family: null, capabilities: CAPABILITIES }],
        },
      });
    },
  );
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/settings/ai');

  const row = page.locator('.config-row');
  await expect(row.getByText('No model chosen')).toBeVisible();
  await expect(row.locator('.model-picker')).toBeVisible();
  expect(modelRequests).toBe(1);
});
