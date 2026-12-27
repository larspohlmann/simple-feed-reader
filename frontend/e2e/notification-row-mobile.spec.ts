import { expect, Locator, Page, test } from '@playwright/test';
import { presetLocalStorage, STUB_PROFILE } from './support/auth';
import {
  MODEL_IN_USE,
  pickModelToAdd,
  saveModelToAdd,
  stubAddingModel,
  stubAiConfigs,
} from './support/ai-models';
import { countTextLines } from './support/first-line';
import { boxOf, rightEdge } from './support/geometry';
import { entryWire, stubOneFeedReader } from './support/reader';
import type { TrendingResponseDto } from '../src/app/reader/trending/trending-page';

const PHONE_WIDTHS = [320, 390];
const LANGUAGES = ['en', 'de', 'fr', 'es'];

/** About twenty characters at the notifications' small size: below it a message breaks every word or two. */
const READABLE_MESSAGE_WIDTH = 130;

interface Notification {
  name: string;
  /** Stubs what raises the notification, opens the reader and returns the notification's row. */
  raise(page: Page): Promise<Locator>;
}

const TRENDING: TrendingResponseDto = {
  window: 'day',
  builtAt: '2026-11-04T08:00:00Z',
  stories: [
    {
      id: 501,
      title: 'Fixture event',
      synopsis: null,
      followed: false,
      outletCount: 1,
      viewed: false,
      shareCount: 0,
      memberCount: 1,
      rising: false,
      newSourceCount: 0,
      newSourcesSince: '2026-11-04T05:00:00Z',
      createdAt: '2026-11-03T08:00:00Z',
      lastAddedAt: '2026-11-04T07:00:00Z',
      leadEntryId: 9001,
      articles: [{ ...entryWire({ id: 9001, title: 'Fixture lead' }), shares: [] }],
      posts: [],
    },
  ],
};

const NOTIFICATIONS: Notification[] = [
  {
    name: 'refresh banner',
    raise: async (page) => {
      await page.route('**/api/refresh**', (route) =>
        route.fulfill({
          json: { status: 'partial', progress: { done: 0, total: 5 }, remaining: 5 },
        }),
      );
      await page.goto('/?view=all');
      await page.locator('.list-header .refresh').click();
      return page.locator('.fetch-banner');
    },
  },
  {
    name: 'empty-catalog warning',
    raise: async (page) => {
      await page.route(/\/api\/me(?:[?#]|$)/, (route) =>
        route.fulfill({ json: { ...STUB_PROFILE, roles: ['ROLE_USER', 'ROLE_ADMIN'] } }),
      );
      await page.goto('/?view=all');
      return page.getByTestId('catalog-empty-warning');
    },
  },
  {
    name: 'error banner',
    raise: async (page) => {
      await page.route(/\/api\/entries(?:[?#]|$)/, (route) => route.abort('internetdisconnected'));
      await page.goto('/?view=all');
      return page.locator('app-error-banner .banner');
    },
  },
  {
    name: 'toast with an action',
    raise: async (page) => {
      let polls = 0;
      await page.route('**/api/recommendations/runs/**', (route) =>
        route.fulfill({
          json: {
            status: polls++ === 0 ? 'running' : 'completed',
            batchesTotal: 1,
            batchesDone: 0,
            error: null,
            background: false,
            streamedChars: 0,
          },
        }),
      );
      await page.goto('/?view=all');
      const toast = page.locator('app-toast .toast');
      await expect(toast.locator('.act')).toBeVisible({ timeout: 15_000 });
      return toast;
    },
  },
  {
    name: 'added-model banner',
    raise: async (page) => {
      await stubAiConfigs(page, [MODEL_IN_USE]);
      await stubAddingModel(page, MODEL_IN_USE);
      await page.goto('/settings/ai');
      await pickModelToAdd(page);
      await saveModelToAdd(page);
      return page.locator('app-ai-section .added');
    },
  },
  {
    name: 'hidden-story placeholder',
    raise: async (page) => {
      await page.route(/\/api\/trending(?:[?#]|$)/, (route) => route.fulfill({ json: TRENDING }));
      await page.route('**/api/trending/hidden', (route) => route.fulfill({ status: 204 }));
      await page.goto('/?view=trending');
      await page.locator('app-story-actions button').first().click();
      return page.locator('.hidden-story-placeholder');
    },
  },
];

for (const { name, raise } of NOTIFICATIONS) {
  for (const width of PHONE_WIDTHS) {
    for (const language of LANGUAGES) {
      test(`the ${name} keeps its message and controls whole at ${width}px in ${language}`, async ({
        page,
      }) => {
        await page.setViewportSize({ width, height: 844 });
        await presetLocalStorage(page, { 'sfr.lang': language });
        await stubOneFeedReader(page, 'Fixture feed');
        const row = await raise(page);
        await expect(row).toBeVisible();
        await page.evaluate(() => document.fonts.ready);

        const message = await boxOf(
          row.locator('.notice-message, .text, .msg, .added-text, .message'),
        );
        expect(message.width).toBeGreaterThan(READABLE_MESSAGE_WIDTH);
        const controls = await row.locator('button, a').all();
        expect(controls.length).toBeGreaterThan(0);
        const rowRight = await rightEdge(row);
        for (const control of controls) {
          expect(await countTextLines(control)).toBe(1);
          expect(await rightEdge(control)).toBeLessThanOrEqual(rowRight);
        }
      });
    }
  }
}
