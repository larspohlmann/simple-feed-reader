import { expect, Page } from '@playwright/test';
import { stubAccountProfile } from './auth';
import { DESKTOP, Surface } from './first-line';
import { ONE_ENTRY, ORGANISE, stubMagazine } from './icon-rows';

/** Icon-lead rows in settings, each with its stubs and the steps that make it render. */
export interface SettingsRow extends Surface {
  open: (page: Page) => Promise<void>;
}

const READY_PROVIDER = {
  id: 1,
  name: 'Existing provider',
  baseUrl: 'https://existing.example.test/v1',
  apiKeyHint: '9876',
  model: 'some-model',
  kind: 'llm',
  ready: true,
  active: true,
  suppressReasoning: true,
  batchConcurrency: 1,
  capabilities: { reasons: true, prompt: true, profile: 'own', tuningFields: [] },
};

/** The AI section folded to its one-line summary of the active, ready provider. */
export const AI_CONNECTION: SettingsRow = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await page.route(
      (url) => url.pathname === '/api/me/ai',
      (route) => route.fulfill({ json: { configs: [READY_PROVIDER], activeId: 1 } }),
    );
  },
  path: '/settings/ai',
  open: (page) => expect(page.locator('.conn.provider-summary .conn-who')).toBeVisible(),
};

/** The health error dialog, opened by a retry that still fails. */
export const HEALTH_DIALOG: SettingsRow = {
  ...ORGANISE,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY, {
      status: 'gone',
      lastErrorMessage: 'HTTP 410 Gone from the feed host',
    });
    await page.route('**/api/refresh**', (route) => route.fulfill({ status: 500, json: {} }));
  },
  open: async (page) => {
    await page.locator('.health-card .health-head').click();
    await page.locator('[data-test=retry] button').click();
    await expect(page.locator('app-health-error-dialog .hero-body')).toBeVisible();
  },
};

const MAIL_STATE = {
  enabled: true,
  host: 'smtp.gmail.com',
  port: 587,
  username: 'someone@gmail.invalid',
  encryption: 'starttls',
  fromAddress: 'someone@gmail.invalid',
  fromName: 'Reader',
  hasPassword: true,
  hasSavedConfig: true,
  envFallbackConfigured: false,
  useProxy: false,
  proxyConfigured: false,
  proxyLabel: '',
};

/** The admin mail section, in graphite, after a test Google rejects for want of an App Password. */
export const GMAIL_HINT: SettingsRow = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await page.route(
      (url) => url.pathname === '/api/admin/mail',
      (route) => route.fulfill({ json: MAIL_STATE }),
    );
    await page.route(
      (url) => url.pathname === '/api/admin/mail/errors',
      (route) => route.fulfill({ json: { failures: [] } }),
    );
    await page.route(
      (url) => url.pathname === '/api/admin/mail/test',
      (route) =>
        route.fulfill({
          json: { ok: false, reason: '534-5.7.9 Application-specific password required' },
        }),
    );
  },
  path: '/',
  open: async (page) => {
    await stubAccountProfile(
      page,
      { theme: 'graphite', sidebarStyle: 'boxed' },
      { profile: { roles: ['ROLE_USER', 'ROLE_ADMIN'] } },
    );
    await page.goto('/settings/admin/mail');
    await page.locator('[data-testid=mail-test-button] button').click();
    await expect(page.locator('.gmail-hint .gmail-hint-body')).toBeVisible();
  },
};
