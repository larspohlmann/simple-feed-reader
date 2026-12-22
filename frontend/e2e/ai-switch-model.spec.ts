import { test, expect, Page } from '@playwright/test';
import { usableAiConfig } from '../src/testing/ai-config-testing';
import { MODEL_IN_USE, stubAiPage } from './support/ai-models';

const SPARE = usableAiConfig({ id: 2, model: 'acme/chat-2' });
const REFUSAL = 'No endpoints found for acme/chat-2.';

function rowOf(page: Page, model: string) {
  const row = page.locator('app-ai-model-row').filter({ hasText: model });
  return { row, radio: row.getByRole('radio') };
}

/** Every request the page sends about a saved model, as "METHOD path". */
function recordModelRequests(page: Page): string[] {
  const requests: string[] = [];
  page.on('request', (request) => {
    const { pathname } = new URL(request.url());
    if (pathname.startsWith('/api/me/ai/configs')) requests.push(`${request.method()} ${pathname}`);
  });
  return requests;
}

/** Answers a switch to SPARE with success, once `release` settles. */
async function stubSwitch(page: Page, release?: Promise<void>): Promise<void> {
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${SPARE.id}/active`,
    async (route) => {
      await release;
      await route.fulfill({ json: { ...SPARE, active: true } });
    },
  );
}

test.beforeEach(({ page }) => stubAiPage(page, [MODEL_IN_USE, SPARE]));

test('one click switches the model', async ({ page }) => {
  let release!: () => void;
  await stubSwitch(page, new Promise((resolve) => (release = resolve)));
  await page.goto('/settings/ai');
  const inUse = rowOf(page, 'acme/chat-1');
  const spare = rowOf(page, 'acme/chat-2');

  await spare.row.getByText('acme/chat-2').click();

  await expect(spare.row.getByText('Checking with api.example.test…')).toBeVisible();
  await expect(inUse.radio).toBeChecked();
  await expect(spare.radio).not.toBeChecked();

  release();

  await expect(spare.radio).toBeChecked();
  await expect(inUse.radio).not.toBeChecked();
  await expect(page.locator('app-ai-status')).toContainText(
    'Using acme/chat-2 from api.example.test.',
  );
});

test('a refused switch leaves the dot on the model in use', async ({ page }) => {
  await page.route(
    (url) => url.pathname === `/api/me/ai/configs/${SPARE.id}/active`,
    (route) =>
      route.fulfill({
        status: 422,
        contentType: 'application/problem+json',
        body: JSON.stringify({
          type: 'ai_provider_rejected',
          title: 'Provider rejected',
          status: 422,
          detail: REFUSAL,
        }),
      }),
  );
  await page.goto('/settings/ai');
  const inUse = rowOf(page, 'acme/chat-1');
  const spare = rowOf(page, 'acme/chat-2');

  await spare.row.getByText('acme/chat-2').click();

  await expect(spare.row.locator('app-error-banner')).toContainText(REFUSAL);
  const group = page.locator('app-settings-group').filter({ has: spare.row });
  await expect(group.locator('app-error-banner')).toHaveCount(1);
  await expect(inUse.radio).toBeChecked();
  await expect(spare.radio).not.toBeChecked();
});

test('arrow keys only move the focus, and Space switches once', async ({ page }) => {
  await stubSwitch(page);
  const requests = recordModelRequests(page);
  await page.goto('/settings/ai');
  const inUse = rowOf(page, 'acme/chat-1');
  const spare = rowOf(page, 'acme/chat-2');

  await inUse.radio.focus();
  for (const [key, focused] of [
    ['ArrowDown', spare],
    ['ArrowUp', inUse],
    ['ArrowRight', spare],
    ['ArrowLeft', inUse],
    ['ArrowDown', spare],
  ] as const) {
    await page.keyboard.press(key);
    await expect(focused.radio).toBeFocused();
    await expect(inUse.radio).toBeChecked();
  }
  expect(requests).toEqual([]);

  await page.keyboard.press('Space');

  await expect(spare.radio).toBeChecked();
  expect(requests).toEqual([`PUT /api/me/ai/configs/${SPARE.id}/active`]);
});
