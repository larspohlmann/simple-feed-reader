import { expect, Page } from '@playwright/test';
import type { CurrentUser } from '../../src/app/core/auth/auth.service';
import type { ReadingLayout } from '../../src/app/reader/reading-layout.service';

// The seeded e2e admin (`bin/console app:e2e:seed-admin`, run by `bin/e2e.sh`);
// overridable so a spec can point at another environment without edits.
export const ADMIN_EMAIL = process.env['E2E_ADMIN_EMAIL'] ?? 'e2e-admin@example.com';
export const ADMIN_PASSWORD = process.env['E2E_ADMIN_PASSWORD'] ?? 'e2e-admin-password-123';

export const STUB_PROFILE = {
  id: 1,
  email: '',
  roles: [] as string[],
  preferences: {},
  catalog: { hasEntries: false },
  mail: { enabled: false },
};

/** Carries a `userId` claim: without one, the reader holds its first list load for `/api/me`. */
export const STUB_TOKEN = 'eyJhbGciOiJub25lIn0.eyJ1c2VySWQiOjF9.stub-signature';

/**
 * Put a token where the route guard looks, without a round trip.
 *
 * `authGuard` only asks `TokenStore.isAuthenticated()`, which is a presence
 * check on this one localStorage key — so a spec that stubs the API it needs
 * can reach a guarded route hermetically, with no Mailpit, no seeded admin and
 * no Docker. Specs that exercise the real login (auth-smoke, onboarding) must
 * keep doing so; this is for the ones testing what happens once you are in.
 */
export async function stubAuthToken(page: Page): Promise<void> {
  await stubAccountApi(page);
  await page.addInitScript((token) => localStorage.setItem('sfr.jwt', token), STUB_TOKEN);
}

/** The account reads alone, for a spec that starts signed out. */
export async function stubAccountApi(page: Page): Promise<void> {
  // Registered first, so it answers only what no other route does: the real backend 401s the stub
  // token, and the interceptor then signs the spec out mid-test, but only where CI is slow (#2016).
  await page.route('**/api/**', (route) => route.fulfill({ status: 404 }));
  await page.route('**/api/setup/status', async (route) => {
    await route.fulfill({
      json: { needsSetup: false, mailEnabled: true, passkeySignInAvailable: false },
    });
  });
  await page.route(/\/api\/me(?:[?#]|$)/, (route) => route.fulfill({ json: STUB_PROFILE }));
  await page.route('**/api/for-you/excluded-networks', (route) =>
    route.fulfill({ json: { excludedNetworks: [] } }),
  );
  await page.route('**/api/all-items/excluded-networks', (route) =>
    route.fulfill({ json: { excludedNetworks: [] } }),
  );
  await page.route('**/api/trending/excluded-networks', (route) =>
    route.fulfill({ json: { excludedNetworks: [] } }),
  );
}

/** Signs in as the seeded e2e admin for real; false when that login is unavailable,
 *  so a spec can skip rather than fail on a stack without the seeded account. */
export async function signInAsAdmin(page: Page): Promise<boolean> {
  await page.goto('/login');
  await page.locator('input[type=email]').fill(ADMIN_EMAIL);
  await page.locator('input[type=password]').fill(ADMIN_PASSWORD);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();

  const sidebar = page.getByRole('navigation', { name: 'Feeds' });
  await expect(sidebar.or(page.getByRole('alert'))).toBeVisible({ timeout: 15_000 });
  return sidebar.isVisible();
}

/** Values the app reads from localStorage at boot, set before every navigation. */
export async function presetLocalStorage(
  page: Page,
  values: Record<string, string>,
): Promise<void> {
  await page.addInitScript((entries) => {
    for (const [key, value] of Object.entries(entries)) localStorage.setItem(key, value);
  }, values);
}

/** Signs in with the reading layout pinned, so a spec takes the shell branch it
 *  measures instead of whatever the previous run left in localStorage. */
export async function signInWithLayout(page: Page, layout: ReadingLayout): Promise<boolean> {
  await presetLocalStorage(page, { 'sfr.layout': layout });
  return signInAsAdmin(page);
}

/**
 * `/api/me` is rewritten, not replaced: the profile carries roles, mail state and
 * AI readiness the shell reads on boot, and a malformed one 401s into a login
 * redirect. `preferences` and `profile` are read per request, so a spec can change them mid-test.
 */
export async function stubMePreferences(
  page: Page,
  preferences: () => Record<string, unknown>,
  profile: () => Partial<Omit<CurrentUser, 'preferences'>> = () => ({}),
): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/me',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      try {
        const response = await route.fetch();
        const account = await response.json();
        await route.fulfill({
          response,
          json: {
            ...account,
            ...profile(),
            preferences: { ...account.preferences, ...preferences() },
          },
        });
      } catch (error) {
        // A fetch the test ended under fails late, and Playwright charges it to the worker's next test.
        if (!page.isClosed() && !isDisposed(error)) throw error;
      }
    },
  );
}

/** The test's end disposes a response shortly before its page counts as closed. */
function isDisposed(error: unknown): boolean {
  return error instanceof Error && error.message.includes('has been disposed');
}

/** An account's saved preferences with nothing switched on that a spec does not ask for. */
export const ACCOUNT_PREFERENCES = {
  scrapeFallbackEnabled: false,
  digest: {
    enabled: false,
    cadence: 'daily',
    sendHour: 8,
    weekday: 1,
    timezone: 'UTC',
    format: 'html',
    imageDelivery: 'embedded',
    imageBaseUrl: null,
    imageBaseUrlDefault: 'https://reader.example.com',
  },
  passkeyOfferAnswered: true,
  magazineStyle: 'boxed',
  sidebarStyle: 'boxed',
  handedness: 'right',
  readingWidth: 'standard',
  trendingEnabled: true,
  confirmMarkRead: true,
  articleLinkMenu: false,
  hiddenTraits: {},
};

/** Fields a stubbed `/api/me` answers over the stub profile, the preferences one by one. */
export type ProfileStub = Partial<Omit<CurrentUser, 'preferences'>> & {
  preferences?: Partial<CurrentUser['preferences']>;
};

/** What a stubbed profile changes beyond its preferences, and the promise its answer waits for. */
export interface AccountProfileStub {
  profile?: ProfileStub;
  release?: Promise<void>;
}

/** `/api/me` answers a full, active profile whose preferences carry `preferences`, once `release` settles. */
export async function stubAccountProfile(
  page: Page,
  preferences: Record<string, unknown>,
  { profile = {}, release }: AccountProfileStub = {},
): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/me',
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      await release;
      await route.fulfill({
        json: {
          ...STUB_PROFILE,
          email: 'account@example.invalid',
          roles: ['ROLE_USER'],
          status: 'active',
          createdAt: '2026-07-01T00:00:00+00:00',
          locale: 'en',
          trialEndsAt: null,
          ai: {
            ready: false,
            model: null,
            capabilities: null,
            summaries: { available: false, model: null },
          } satisfies CurrentUser['ai'],
          emailVerified: true,
          ...profile,
          preferences: { ...ACCOUNT_PREFERENCES, ...profile.preferences, ...preferences },
        },
      });
    },
  );
}
