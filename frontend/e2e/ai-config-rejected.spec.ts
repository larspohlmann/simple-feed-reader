import { test, expect } from '@playwright/test';
import { MODEL_IN_USE, stubAiPage } from './support/ai-models';

const ADDRESS = 'https://rejected.example.test/v1';
const OVER_LONG_KEY = 'a'.repeat(513);
const SERVER_MESSAGE = 'This value is too long. It should have 512 characters or less.';

/**
 * The three faults of #415 in one pass: the banner must name the field with
 * the server's own sentence, it must sit in the form that failed, and the
 * typed values must survive.
 */
test('a rejected provider keeps the typed values and names the field', async ({ page }) => {
  await stubAiPage(page, [MODEL_IN_USE]);
  await page.route(
    (url) => url.pathname === '/api/me/ai/configs',
    (route) =>
      route.fulfill({
        status: 422,
        contentType: 'application/problem+json',
        body: JSON.stringify({
          type: 'validation_error',
          title: 'Validation failed',
          status: 422,
          detail: 'One or more fields are invalid.',
          errors: { apiKey: [SERVER_MESSAGE] },
        }),
      }),
  );
  await page.goto('/settings/ai');

  await page.getByRole('button', { name: 'Connect another provider' }).click();
  const form = page.locator('app-ai-provider-form');
  await form.getByRole('combobox').selectOption({ label: 'Other address…' });
  await form.locator('input[type=url]').fill(ADDRESS);
  await form.locator('input[type=password]').fill(OVER_LONG_KEY);
  await form.getByRole('button', { name: 'Connect', exact: true }).click();

  await expect(form.locator('app-error-banner')).toHaveText(`API key: ${SERVER_MESSAGE}`);
  const group = page.locator('app-settings-group').filter({ has: form });
  await expect(group.locator('app-error-banner')).toHaveCount(1);

  await expect(form.locator('input[type=url]')).toHaveValue(ADDRESS);
  await expect(form.locator('input[type=password]')).toHaveValue(OVER_LONG_KEY);
});
