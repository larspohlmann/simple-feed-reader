import { expect, Page, test } from '@playwright/test';
import type { LabelPill, LabelTalliesResponse } from '../src/app/reader/labels/labels.models';
import { aLabelTally } from '../src/testing/label-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { entryWire, stubEntryStates, stubOneFeedReader } from './support/reader';

/** #3228: a label's list takes the unread switch and Mark all read, and the sidebar counts its unread posts. */
const WORK: LabelPill = { id: 3, name: 'Work', color: null, icon: null };
const UNREAD_POST = entryWire({ id: 1, title: 'A post still to read', labels: [WORK] });
const READ_POST = entryWire({ id: 2, title: 'A post read before', labels: [WORK], isHidden: true });

const VIEWPORTS = {
  desktop: { viewport: { width: 1280, height: 900 } },
  phone: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
};

function talliesWith(unreadCount: number): LabelTalliesResponse {
  return {
    labels: [aLabelTally({ ...WORK, articleCount: 2, unreadCount })],
    unlabeled: { favoriteCount: 0, keptCount: 0 },
    labeledCount: 2,
    unreadLabeledCount: unreadCount,
  };
}

/** Holds the label's two posts and answers with the body of the mark-read once it came. */
async function stubLabel(page: Page): Promise<{ markedRead: unknown }> {
  const server: { markedRead: unknown } = { markedRead: null };
  const unreadPosts = () => (server.markedRead === null ? [UNREAD_POST] : []);

  await stubOneFeedReader(page, 'Fixture feed');
  await stubAccountProfile(page, {});
  await stubEntryStates(page, [UNREAD_POST, READ_POST]);
  await page.route(
    (url) => url.pathname === '/api/labels',
    (route) => route.fulfill({ json: talliesWith(unreadPosts().length) }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries' && url.searchParams.get('label') === String(WORK.id),
    (route) => {
      const isUnreadOnly = new URL(route.request().url()).searchParams.get('unread') === '1';
      const entries = isUnreadOnly ? unreadPosts() : [UNREAD_POST, READ_POST];
      return route.fulfill({ json: { entries, nextCursor: null } });
    },
  );
  await page.route(
    (url) => url.pathname === `/api/entries/labeled/${WORK.id}/mark-read`,
    (route) => {
      server.markedRead = route.request().postDataJSON();
      return route.fulfill({ status: 204 });
    },
  );
  return server;
}

for (const [device, use] of Object.entries(VIEWPORTS)) {
  test.describe(`a label's list on a ${device}`, () => {
    test.use(use);

    test('narrows to its unread posts and is marked read', async ({ page }) => {
      const server = await stubLabel(page);
      await presetLocalStorage(page, { 'sfr.layout': 'list' });
      const sidebar = page.getByRole('navigation', { name: 'Feeds' });
      const labelRow = sidebar.locator('app-sidebar-collection[collection="labeled"] .label-row');
      const openSidebar = async () => {
        if (device === 'phone') await page.getByRole('button', { name: 'Toggle sidebar' }).click();
      };
      const heading = page.locator('.list-header');
      const rows = page.locator('.rows article');

      await page.goto('/');
      await openSidebar();
      await sidebar.getByRole('button', { name: 'Show or hide your labels' }).click();
      await expect(labelRow.locator('.count')).toHaveText('1');
      await labelRow.getByRole('link', { name: 'Work' }).click();

      await expect(heading.getByRole('heading', { name: 'Work 2 items' })).toBeVisible();
      await expect(rows).toHaveCount(2);

      await heading.getByRole('switch', { name: 'only unread' }).click();

      await expect(heading.getByRole('heading', { name: 'Work 1 unread' })).toBeVisible();
      await expect(rows).toHaveCount(1);
      await expect(rows).toContainText(UNREAD_POST.title);

      await heading.getByRole('button', { name: 'Mark all read' }).click();
      await page.getByRole('dialog').getByRole('button', { name: 'Mark all read' }).click();

      await expect(page.getByText("You're all caught up.")).toBeVisible();
      expect(server.markedRead).toEqual({ until: expect.any(String) });
      await openSidebar();
      await expect(labelRow.getByRole('link', { name: 'Work' })).toBeVisible();
      await expect(labelRow.locator('.count')).toHaveCount(0);
    });
  });
}
