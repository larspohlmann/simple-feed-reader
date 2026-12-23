import { expect, Page } from '@playwright/test';
import { makeTag } from '../../src/app/reader/testing/tag.factory';
import { aiConfig, usableAiConfig } from '../../src/testing/ai-config-testing';
import { profileRun, profileState } from '../../src/testing/profile-settings';
import { recommendationState } from '../../src/testing/recommendation-settings';
import { stubAiConfigs } from './ai-models';
import { DESKTOP, Surface } from './first-line';
import { ONE_ENTRY, stubMagazine, TAGS } from './icon-rows';

/** Settings surfaces that show pills, each with data of its own. */
type Viewport = Surface['viewport'];

const ADMIN: Surface['profile'] = { roles: ['ROLE_USER', 'ROLE_ADMIN'] };

export async function stubJson(page: Page, pathname: string, body: unknown): Promise<void> {
  await page.route(
    (url) => url.pathname === pathname,
    (route) => route.fulfill({ json: body }),
  );
}

const debugCall = (id: number, verdict: string) => ({
  id,
  runId: 5,
  phase: 'batch',
  batchNumber: id,
  attempt: 1,
  verdict,
  requestBytes: 20480,
  responseBytes: 4096,
  wireBytes: 0,
  streamingText: null,
  createdAt: '2026-11-24T10:00:00+00:00',
  finishedAt: '2026-11-24T10:00:30+00:00',
  errorDetail: null,
  finishReason: null,
  adjustment: null,
});

const run = (id: number, status: string) => ({
  kind: 'for_you',
  id,
  status,
  createdAt: '2026-11-24T10:00:00+00:00',
});

const historyRow = (id: number, status: string) => ({
  ...run(id, status),
  providerHost: 'api.example.test',
  model: 'acme/chat-1',
  completedAt: '2026-11-24T10:01:00+00:00',
  durationSeconds: 60,
  promptTokens: 1200,
  completionTokens: 300,
  reasoningTokens: 0,
  cachedTokens: 0,
  costNanoCredits: 1_000_000,
});

/** Three models (two scoring, one of them in use, and an unfinished one), a debug log and a run history. */
export const aiSection = (viewport: Viewport): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubAiConfigs(page, [
      usableAiConfig({ id: 1, model: 'acme/chat-1', kind: 'scoring', active: true }),
      usableAiConfig({ id: 2, model: 'acme/rank-2', kind: 'scoring' }),
      aiConfig({ id: 3, baseUrl: 'https://other.example.test/v1' }),
    ]);
    await stubJson(page, '/api/me/ai/recommendations', recommendationState({ debugEnabled: true }));
    await stubJson(page, '/api/recommendations/runs/debug-log', {
      run: {
        ...run(5, 'completed'),
        error: null,
        attempts: 1,
        maxAttempts: 3,
        transportFailures: 0,
        maxTransportFailures: 3,
        completedAt: '2026-11-24T10:01:00+00:00',
      },
      runs: [run(5, 'completed')],
      entries: ['usable', 'transport-failed', 'unusable'].map((verdict, index) =>
        debugCall(index + 1, verdict),
      ),
    });
    await stubJson(page, '/api/recommendations/runs/history', {
      totalCostNanoCredits: 4_000_000,
      months: [{ month: '2026-11', runCount: 4, costNanoCredits: 4_000_000 }],
      latest: {
        month: '2026-11',
        runs: ['completed', 'failed', 'cancelled', 'running'].map((status, index) =>
          historyRow(9 - index, status),
        ),
        nextCursor: null,
      },
    });
  },
  path: '/settings/ai',
});

const openDisclosureAround = (inside: string) => async (page: Page) => {
  await page.locator(`app-disclosure:has(${inside})`).first().locator('summary').first().click();
  await expect(page.locator(inside)).toBeVisible();
};

export const openDebugLog = openDisclosureAround('app-recommendation-debug-log');
export const openRunHistory = openDisclosureAround('app-recommendation-run-history');

/** For You with a profile run whose calls each took a second attempt. */
export const profileLog = (viewport: Viewport): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubAiConfigs(page, [usableAiConfig({ id: 3, active: true })]);
    await stubJson(page, '/api/me/ai/recommendations', recommendationState());
    await stubJson(page, '/api/me/ai/profile', profileState({ debugEnabled: true }));
    await stubJson(page, '/api/me/ai/profile/runs/current', profileRun());
    await stubJson(page, '/api/me/ai/profile/runs/current/log', {
      entries: ['transport-failed', 'usable'].map((verdict, index) => ({
        ...debugCall(index + 1, verdict),
        phase: 'distill',
        batchNumber: null,
        attempt: 2,
      })),
    });
  },
  path: '/settings/for-you',
});

export async function openProfileLog(page: Page): Promise<void> {
  const disclosures = page.locator('app-disclosure:has(app-profile-debug-log)');
  await disclosures.first().locator('summary').first().click();
  await disclosures.last().locator('summary').first().click();
  await expect(page.locator('app-profile-debug-log .debug-entry__row').first()).toBeVisible();
}

const FOLLOWED_FEED = 'https://gamma.fixtures.invalid/feed.xml';

/** The feed directory of one country, with a followed site; no `countries` shows the scope picker. */
export const directory = (viewport: Viewport, countries: string[] = ['DE']): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY, { feedUrl: FOLLOWED_FEED });
    await stubJson(page, '/api/feed-directory/index', {
      countries: [
        { code: 'DE', name: 'Germany', sites: 3, languages: { de: 3 } },
        { code: 'FR', name: 'France', sites: 1, languages: { fr: 1 } },
      ],
      languages: { de: 3, fr: 1 },
    });
    await stubJson(page, '/api/feed-directory/countries/DE', {
      country: 'DE',
      categories: ['News', 'Tech'],
      languages: ['de'],
      domains: [
        ['gamma.fixtures.invalid', 3, 800, [0], [[0, 0, [FOLLOWED_FEED]]], 'Gamma fixture site'],
      ],
    });
  },
  profile: {
    preferences: {
      feedDirectoryScope: { countries, languages: countries.length ? ['de'] : [] },
    },
  },
  path: '/settings/feed-directory',
});

/** Organise with one feed that carries `names` as tags. */
export const organise = (viewport: Viewport, names = ['Technology', 'Harbour']): Surface => ({
  viewport,
  stub: (page) =>
    stubMagazine(page, ONE_ENTRY, {
      tags: names.map((name, index) => makeTag(index + 20, name, { icon: 'home' })),
    }),
  path: '/settings/organise',
});

export async function openFeedList(page: Page): Promise<void> {
  await page.locator('[data-test=view-list]').click();
  await expect(page.locator('app-organise-feed-row')).toBeVisible();
}

export async function filterByFirstTag(page: Page): Promise<void> {
  const toggle = page.locator('[data-test=tag-filter]');
  await toggle.click();
  await page.locator('app-organise-section .pop input[type=checkbox]').nth(1).check();
  await toggle.click();
}

/** The settings navigation beside Organise, with an unhealthy feed, a failed mail and an update. */
export const NAVIGATION: Surface = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY, { status: 'gone', tags: TAGS });
    await stubJson(page, '/api/admin/mail/errors', {
      failures: [
        {
          kind: 'digest',
          recipient: 'ada@example.invalid',
          error: '550 refused',
          at: '2026-11-23T10:00:00+00:00',
        },
      ],
    });
    await stubJson(page, '/api/version', {
      version: 'v1.0.0',
      commit: 'abc',
      builtAt: '2026-11-01T00:00:00Z',
      updateAvailable: true,
      latest: { version: 'v9.9.9', notesUrl: 'https://releases.invalid/' },
    });
  },
  profile: ADMIN,
  path: '/settings/organise',
};

/** The retention form with a changed value, so its save bar says so. */
export const retention = (viewport: Viewport): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubJson(page, '/api/admin/retention', {
      entryRetentionDays: 90,
      socialRetentionDays: 30,
    });
  },
  profile: ADMIN,
  path: '/settings/admin/retention',
});

export async function changeRetention(page: Page): Promise<void> {
  await page.locator('app-retention-section input[type=number]').first().fill('120');
}

const adminAccount = (id: number, email: string, status: string) => ({
  id,
  email,
  status,
  roles: ['ROLE_USER'],
  createdAt: '2026-07-01T00:00:00+00:00',
  approvedAt: '2026-07-02T00:00:00+00:00',
  identities: [],
  feedsCount: 12,
  tagsCount: 3,
  lastLoginAt: '2026-11-01T08:00:00+00:00',
  trialEndsAt: null,
  maxSubscriptions: null,
});

/** The admin's user list, its first row a suspended account. */
export const adminUsers = (viewport: Viewport): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubJson(page, '/api/admin/users', {
      users: [
        adminAccount(2, 'gone@example.invalid', 'suspended'),
        adminAccount(3, 'ada@example.invalid', 'active'),
      ],
    });
  },
  profile: ADMIN,
  path: '/settings/admin/users',
});

/** The admin's catalog with a disabled category that holds a disabled feed. */
export const adminCatalog = (viewport: Viewport): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubJson(page, '/api/admin/catalog', {
      categories: [
        {
          id: 1,
          key: 'tech',
          name: 'Technology',
          icon: 'memory',
          color: '#3b82f6',
          position: 0,
          enabled: false,
          locked: false,
        },
      ],
      feeds: [
        {
          id: 10,
          categoryId: 1,
          title: 'Old feed',
          url: 'https://old.fixtures.invalid/feed.xml',
          siteUrl: null,
          description: null,
          sourceFormat: 'xml',
          position: 0,
          enabled: false,
          locked: false,
        },
      ],
    });
    await stubJson(page, '/api/admin/catalog/bundled', { available: false });
  },
  profile: ADMIN,
  path: '/settings/admin/catalog',
});
