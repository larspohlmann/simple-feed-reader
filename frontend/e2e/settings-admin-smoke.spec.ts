import { test, expect, Locator, Page } from '@playwright/test';
import { signInAsAdmin } from './support/auth';

test('settings shell navigates sections; admin pages live inside it', async ({ page }) => {
  // About a dozen page loads: 16 to 21 s beside other workers, too close to the 30 s default.
  test.slow();
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  // Open Settings from the account menu. On the desktop viewport the bare
  // /settings url forwards to the first section, Preferences (#2529).
  await page.getByRole('button', { name: 'Account' }).click();
  await page.getByRole('menuitem', { name: 'Settings' }).click();
  // The settings routes load first; beside other workers that outlasts the 5 s default.
  await expect(page).toHaveURL(/\/settings\/preferences$/, { timeout: 20_000 });
  await expect(page.getByRole('heading', { name: 'Settings' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Preferences' })).toBeVisible();

  // The rail navigates between sections.
  const nav = page.getByRole('navigation', { name: 'Settings' });
  await nav.getByRole('link', { name: 'Organise' }).click();
  await expect(page).toHaveURL(/\/settings\/organise$/);
  await expect(page.getByRole('heading', { name: 'Organise' })).toBeVisible();
  const feedsGroup = nav.getByRole('button', { name: 'Feeds' });
  await expect(feedsGroup).toHaveAttribute('aria-expanded', 'false');
  await feedsGroup.click();
  await expect(feedsGroup).toHaveAttribute('aria-expanded', 'true');
  await nav.getByRole('link', { name: 'Import & export' }).click();
  await expect(page).toHaveURL(/\/settings\/import$/);
  await expect(page.getByRole('heading', { name: 'Import & export' })).toBeVisible();

  // The New-tag dialog still opens from Organise (no network write).
  await nav.getByRole('link', { name: 'Organise' }).click();
  await page.getByRole('button', { name: 'New tag' }).click();
  const dialog = page.getByRole('dialog', { name: 'New tag' });
  await expect(dialog).toBeVisible();
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(dialog).toBeHidden();

  // The retired Tags url forwards to Organise, so an old bookmark still lands (#714).
  await page.goto('/settings/tags');
  await expect(page).toHaveURL(/\/settings\/organise$/);

  // Pre-#180 admin urls redirect into the shell.
  await page.goto('/admin/users');
  await expect(page).toHaveURL(/\/settings\/admin\/users$/);
  await expect(page.getByRole('heading', { name: 'Users' })).toBeVisible();
  await expect(page.getByRole('group', { name: 'Filter by status' })).toBeVisible();

  // Landing on an admin page opens the closed Admin group around it.
  await page.goto('/settings/admin/mail');
  await expect(nav.getByRole('button', { name: 'Admin' })).toHaveAttribute('aria-expanded', 'true');
  await expect(nav.getByRole('link', { name: 'Outgoing mail' })).toBeVisible();

  // The catalog renders read-only rows and its category dialog opens (no write).
  await page.goto('/settings/admin/catalog');
  // The whole catalog loads first; beside other workers that outlasts the 5 s default.
  await expect(page.getByTestId('add-category')).toBeVisible({ timeout: 20_000 });
  await page.getByTestId('add-category').click();
  const categoryDialog = page.getByRole('dialog', { name: 'New category' });
  await expect(categoryDialog).toBeVisible();
  await categoryDialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(categoryDialog).toBeHidden();

  // The admin can open one account's detail page from the list.
  await page.goto('/settings/admin/users');
  const firstUser = page.locator('a[href^="/settings/admin/users/"]').first();
  await expect(firstUser).toBeVisible();
  await firstUser.click();
  await expect(page).toHaveURL(/\/settings\/admin\/users\/\d+$/);
  await expect(page.getByRole('heading', { name: 'Limits' })).toBeVisible();
  // Not Danger zone: on a fresh database the first account is the signed-in admin, who gets none.
  await expect(page.getByRole('heading', { name: 'Account', exact: true })).toBeVisible();
});

/** Every tag group on Organise, untagged excluded: only a real tag offers the
 *  edit button, and only a real tag can be reordered or renamed. */
function tagGroups(page: Page) {
  return page
    .locator('app-organise-tag-group')
    .filter({ has: page.getByRole('button', { name: 'Edit tag' }) });
}

/** A parent's group contains its children's groups, so the innermost match is
 *  the tag's own group. */
function tagGroupByName(page: Page, name: string) {
  return tagGroups(page)
    .filter({ has: page.locator('.head .name', { hasText: name }) })
    .last();
}

/** The group's own header, where its actions live, never a nested child's. */
function tagHead(page: Page, name: string) {
  return tagGroupByName(page, name).locator('.head').first();
}

async function createTag(page: Page, name: string, parent?: string): Promise<void> {
  await page.getByRole('button', { name: 'New tag' }).click();
  const dialog = page.getByRole('dialog', { name: 'New tag' });
  await dialog.locator('#tag-name').fill(name);
  if (parent) await dialog.locator('#tag-parent').selectOption({ label: parent });
  await saveTagDialog(page, dialog, 'POST');
  await expect(tagGroupByName(page, name)).toBeVisible();
}

/** Waits on the save itself, not a few seconds of dialog: a slow save the test gave up on landed after
 *  the cleanup looked for its tag, and the tag outlived the run (#2815). */
async function saveTagDialog(page: Page, dialog: Locator, method: 'POST' | 'PATCH'): Promise<void> {
  const saved = page.waitForResponse(
    (candidate) =>
      candidate.request().method() === method &&
      /^\/api\/tags(\/\d+)?$/.test(new URL(candidate.url()).pathname),
  );
  await dialog.getByRole('button', { name: 'Save' }).click();
  expect((await saved).ok()).toBe(true);
  await expect(dialog).toBeHidden();
}

/** Renames one owned tag through the shared tag dialog — the one editor for a
 *  tag now that the Tags page is gone (#714). */
async function renameTag(page: Page, from: string, to: string): Promise<void> {
  await tagHead(page, from).getByRole('button', { name: 'Edit tag' }).click();
  const dialog = page.getByRole('dialog', { name: 'Edit tag' });
  await dialog.locator('#tag-name').fill(to);
  await saveTagDialog(page, dialog, 'PATCH');
  await expect(tagGroupByName(page, to)).toBeVisible();
}

async function expectTagBefore(page: Page, before: string, after: string): Promise<void> {
  await expect
    .poll(
      async () => {
        const names = await tagGroups(page).locator('.head .name').allTextContents();
        const beforeIndex = names.indexOf(before);
        const afterIndex = names.indexOf(after);
        return beforeIndex >= 0 && afterIndex >= 0 && beforeIndex < afterIndex;
      },
      { timeout: 20_000 },
    )
    .toBe(true);
}

async function moveTagDown(page: Page, name: string): Promise<void> {
  const response = page.waitForResponse(
    (candidate) =>
      candidate.request().method() === 'PATCH' &&
      new URL(candidate.url()).pathname.endsWith('/api/tags/reorder') &&
      candidate.ok(),
  );
  await tagHead(page, name).locator('[data-test="tag-down"]').click();
  await response;
}

/**
 * Deletes a tag by its current visible name through the real UI flow (the
 * group's Delete button, then the destructive confirm dialog) so a run never
 * leaves fixture debris behind for the next one.
 */
async function deleteTagByName(page: Page, name: string): Promise<void> {
  const group = tagGroupByName(page, name);
  if ((await group.count()) === 0) return;
  await tagHead(page, name).getByRole('button', { name: 'Delete tag' }).click();
  const confirmDialog = page.getByRole('alertdialog');
  const response = page.waitForResponse(
    (candidate) =>
      candidate.request().method() === 'DELETE' &&
      /\/api\/tags\/\d+$/.test(new URL(candidate.url()).pathname) &&
      candidate.ok(),
  );
  await confirmDialog.getByRole('button', { name: /^(delete|löschen)$/i }).click();
  await response;
  await expect(confirmDialog).toBeHidden();
  await expect(group).toHaveCount(0);
}

test('a tag can be reordered and renamed from Organise', async ({ page }) => {
  // Thirteen UI round trips, each reloading the tag list: about 14 s alone and
  // up to 27 s beside other workers, too close to the 30 s default (#2134).
  test.slow();
  const signedIn = await signInAsAdmin(page);
  test.skip(!signedIn, 'seeded admin login unavailable (run app:e2e:seed-admin against the stack)');

  await page.goto('/settings/organise');

  // The page loads before it has anything to show — wait past the skeleton
  // rather than assuming groups exist yet.
  await expect(page.locator('app-skeleton')).toHaveCount(0);

  // The two tags live under a parent this test owns: a reorder must list every
  // sibling, and parallel specs add and remove root tags on this shared admin,
  // which would make the page's root list stale and the reorder a 4xx (#2134).
  const run = Date.now();
  const parentName = `E2E reorder parent ${run}`;
  const firstName = `E2E reorder tag ${run}-0`;
  const secondName = `E2E reorder tag ${run}-1`;
  const renamedTo = `E2E renamed ${run}`;

  try {
    await createTag(page, parentName);
    await createTag(page, firstName, parentName);
    await createTag(page, secondName, parentName);

    // Reorder through the header's own arrow, not a drag: the arrows are the
    // keyboard-reachable path and they exercise the same reorder request.
    await moveTagDown(page, firstName);
    await expectTagBefore(page, secondName, firstName);

    // The new order is the server's, not just a local list splice — reload
    // and check it stuck.
    await page.reload();
    await expectTagBefore(page, secondName, firstName);

    // Actually change the name, not merely open the dialog, and confirm the
    // save both updates the header and survives a reload.
    await renameTag(page, secondName, renamedTo);
    await page.reload();
    await expect(tagGroupByName(page, renamedTo)).toBeVisible();

    await renameTag(page, renamedTo, secondName);

    // Restore the owned pair's order before cleanup, proving the reverse write
    // as well without touching any pre-existing tag.
    await moveTagDown(page, secondName);
    await expectTagBefore(page, firstName, secondName);
  } finally {
    let cleanupFailure: unknown;
    for (const name of [firstName, secondName, renamedTo, parentName]) {
      try {
        await deleteTagByName(page, name);
      } catch (error) {
        cleanupFailure ??= error;
      }
    }
    if (cleanupFailure) throw cleanupFailure;
  }
});
