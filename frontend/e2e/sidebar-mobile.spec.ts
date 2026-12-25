import { test, expect, Page } from '@playwright/test';
import { aFollowedStoryWire } from '../src/testing/entry-testing';
import { labelTallies } from '../src/testing/label-testing';
import { aSubscription } from '../src/testing/subscription-testing';
import { settleAnimations } from './support/animations';
import { signInAsAdmin } from './support/auth';
import { savedSearchesJson, subscriptionsJson } from './support/reader';
import { makeTag } from '../src/app/reader/testing/tag.factory';

const NEWS_TAG = makeTag(1, 'News', { position: 0 });

/** A stubbed sidebar: one tagged feed under News, one untagged. Stubbed rather
 *  than seeded because this measures geometry and interaction, and a fixed
 *  tree keeps the assertions deterministic. */
const SUBS = subscriptionsJson([
  aSubscription({
    id: 5,
    feedId: 55,
    title: 'The Verge',
    unreadCount: 3,
    entryCount: 3,
    tags: [NEWS_TAG],
  }),
  aSubscription({
    id: 6,
    feedId: 66,
    title: 'Daring Fireball',
    position: 1,
    unreadCount: 1,
    entryCount: 1,
  }),
]);

async function stubSidebarData(page: Page): Promise<void> {
  await page.route('**/api/subscriptions', (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({ status: 200, json: SUBS })
      : route.fallback(),
  );
  await page.route('**/api/tags', (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({ status: 200, json: { tags: [NEWS_TAG] } })
      : route.fallback(),
  );
  await page.route('**/api/entries*', (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({ status: 200, json: { entries: [], nextCursor: null } })
      : route.fallback(),
  );
  await page.route('**/api/labels', (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({ status: 200, json: labelTallies() })
      : route.fallback(),
  );
  await page.route('**/api/saved-searches', (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({ status: 200, json: savedSearchesJson() })
      : route.fallback(),
  );
  await page.route('**/api/trending/followed', (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({
          status: 200,
          json: { stories: [aFollowedStoryWire({ headline: 'Harbour bridge' })] },
        })
      : route.fallback(),
  );
}

test.describe('Sidebar on a phone', () => {
  // isMobile + hasTouch make `(pointer: coarse)` match, which is what switches
  // the sidebar to touch density and reveals the Organise switch.
  test.use({ viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });

  test('drawer navigation, organise mode and the action sheet stay on-screen', async ({ page }) => {
    await stubSidebarData(page);
    const signedIn = await signInAsAdmin(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    // Open the drawer.
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    const sidebar = page.getByRole('navigation', { name: 'Feeds' });
    await expect(sidebar).toBeVisible();
    // A full-height sheet over the app bar (#1749).
    const drawer = page.locator('aside.sidebar');
    expect((await drawer.boundingBox())!.y).toBe(0);

    // Navigation mode: 44px rows, and the chevron zone expands without navigating.
    const newsRow = sidebar.getByRole('link', { name: /News/ });
    await expect(newsRow).toBeVisible();
    expect((await newsRow.boundingBox())!.height).toBeGreaterThanOrEqual(44);
    const chevron = sidebar.getByRole('button', { name: 'Toggle News' });
    expect((await chevron.boundingBox())!.width).toBeGreaterThanOrEqual(44);
    await chevron.click();
    await expect(sidebar.getByRole('link', { name: /The Verge/ })).toBeVisible();

    // Organise mode strips the drawer down to the organisable structure.
    await sidebar.getByRole('switch', { name: 'Organise' }).click();
    await expect(sidebar.getByRole('link', { name: /All items/ })).toBeHidden();
    await expect(sidebar.getByRole('button', { name: 'Refresh' })).toBeHidden();

    // Every folder starts collapsed, also News, which was open in the drawer.
    await expect(sidebar.getByRole('button', { name: 'Manage News' })).toBeHidden();
    await sidebar.getByRole('button', { name: 'Toggle tags' }).click();
    await expect(sidebar.getByRole('button', { name: 'Manage News' })).toBeVisible();
    await expect(sidebar.getByText('The Verge')).toBeHidden();

    await sidebar.getByRole('button', { name: 'Show or hide followed stories' }).click();
    await sidebar.getByRole('button', { name: 'Manage Harbour bridge' }).click();
    const storySheet = page.getByRole('menu', { name: 'Harbour bridge' });
    await expect(storySheet.getByRole('menuitem', { name: 'Unfollow story' })).toBeVisible();
    await page.locator('.cdk-overlay-backdrop').click({ position: { x: 10, y: 10 } });
    await expect(storySheet).toBeHidden();

    // The row menu is a bottom sheet, fully inside the viewport (#185: the old
    // popover could leave the screen).
    await sidebar.getByRole('button', { name: 'Manage News' }).click();
    const sheet = page.getByRole('menu', { name: 'News' });
    await expect(sheet).toBeVisible();
    // The sheet slides up over 0.2s; toBeVisible resolves at animation start,
    // while the sheet is still translated below the viewport. The quality bar
    // is about the resting geometry, so let the enter animation finish first.
    await settleAnimations(page.locator('app-action-sheet'));
    const box = (await sheet.boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(375 + 1);
    expect(box.y + box.height).toBeLessThanOrEqual(667 + 1);
    await expect(sheet.getByRole('menuitem', { name: 'Delete tag' })).toBeVisible();
    await expect(sheet.getByRole('menuitem', { name: 'Move up' })).toBeDisabled();
    await expect(sheet.getByRole('menuitem', { name: 'Move down' })).toBeDisabled();

    // Backdrop dismisses the sheet; toggling Organise off restores navigation.
    await page.locator('.cdk-overlay-backdrop').click({ position: { x: 10, y: 10 } });
    await expect(sheet).toBeHidden();
    await sidebar.getByRole('switch', { name: 'Organise' }).click();
    await expect(sidebar.getByRole('link', { name: /All items/ })).toBeVisible();
    await expect(sidebar.getByRole('link', { name: /The Verge/ })).toBeVisible();

    // The sheet's own close button dismisses it.
    await sidebar.getByRole('button', { name: 'Close sidebar' }).click();
    await expect(drawer).not.toHaveClass(/\bopen\b/);
  });

  test('a feed dragged out of a tag lands in the collapsed Feeds list', async ({ page }) => {
    // Tall enough to keep the drag clear of the edges, where the list scrolls under the pointer.
    await page.setViewportSize({ width: 375, height: 1000 });
    await stubSidebarData(page);
    await page.route('**/api/subscriptions/5/move-to-tag', (route) =>
      route.fulfill({ status: 200, json: { subscription: SUBS.subscriptions[0] } }),
    );
    const signedIn = await signInAsAdmin(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    const sidebar = page.getByRole('navigation', { name: 'Feeds' });
    await sidebar.getByRole('switch', { name: 'Organise' }).click();
    await sidebar.getByRole('button', { name: 'Toggle tags' }).click();
    await sidebar.getByRole('button', { name: 'Toggle News' }).click();
    await expect(sidebar.getByText('Daring Fireball')).toBeHidden();

    await expect(
      sidebar.getByRole('button', { name: 'Show or hide followed stories' }),
    ).toBeVisible();
    const handle = sidebar.locator('.tagfeeds .handle').first();
    await settleAnimations(page.locator('aside.sidebar'));
    const grip = (await handle.boundingBox())!;
    const x = grip.x + grip.width / 2;
    const y = grip.y + grip.height / 2;
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + 2, y + 12, { steps: 4 });
    await expect(sidebar.getByText('Daring Fireball')).toBeVisible();
    const feeds = (await sidebar.locator('.feedlist').boundingBox())!;
    await page.mouse.move(x + 20, feeds.y + feeds.height / 2, { steps: 15 });
    const move = page.waitForRequest(
      (request) =>
        request.method() === 'PATCH' && request.url().endsWith('/subscriptions/5/move-to-tag'),
      { timeout: 5_000 },
    );
    await page.mouse.up();

    expect((await move).postDataJSON()).toMatchObject({ toTagId: null });
  });

  test('a swipe below an empty list opens the drawer (#2046)', async ({ page }) => {
    await stubSidebarData(page);
    const signedIn = await signInAsAdmin(page);
    test.skip(
      !signedIn,
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );
    await expect(page.locator('app-list-empty-state')).toBeVisible();

    await page.evaluate(() => {
      const y = innerHeight - 80;
      const target = document.elementFromPoint(40, y)!;
      const fire = (type: string, x: number): void => {
        const touches =
          type === 'touchend' ? [] : [new Touch({ identifier: 1, target, clientX: x, clientY: y })];
        target.dispatchEvent(new TouchEvent(type, { bubbles: true, cancelable: true, touches }));
      };
      fire('touchstart', 40);
      fire('touchmove', 140);
      fire('touchmove', 240);
      fire('touchend', 240);
    });

    await expect(page.locator('aside.sidebar')).toHaveClass(/\bopen\b/);
  });
});
