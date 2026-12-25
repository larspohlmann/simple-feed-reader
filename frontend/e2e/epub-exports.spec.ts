import { expect, Page, test } from '@playwright/test';
import type { LabelPill } from '../src/app/reader/labels/labels.models';
import type { EpubExportDto } from '../src/app/reader/export/epub-exports-api';
import { aLabelTally, labelTallies } from '../src/testing/label-testing';
import { presetLocalStorage, stubAccountProfile } from './support/auth';
import { stubOneFeedReader } from './support/reader';

/** #3236: an EPUB is queued from a label's menu and downloaded from Settings once it is built. */
const WORK: LabelPill = { id: 3, name: 'Work', color: null, icon: null };

const PREPARING: EpubExportDto = {
  id: 1,
  name: 'Work',
  status: 'preparing',
  articleCount: 25,
  preparedCount: 8,
  sizeBytes: null,
  createdAt: '2026-12-21T10:40:00+00:00',
};

const READY: EpubExportDto = {
  ...PREPARING,
  status: 'ready',
  preparedCount: 25,
  sizeBytes: 4_404_019,
};

/** Answers the first list with the book being built and every later one with it finished. */
async function stubExports(page: Page): Promise<{ queued: unknown }> {
  const server: { queued: unknown } = { queued: null };
  let listed = 0;

  await stubOneFeedReader(page, 'Fixture feed');
  await stubAccountProfile(page, {});
  await page.route(
    (url) => url.pathname === '/api/labels',
    (route) =>
      route.fulfill({
        json: labelTallies({
          labels: [aLabelTally({ ...WORK, articleCount: 25 })],
          labeledCount: 25,
        }),
      }),
  );
  await page.route(
    (url) => url.pathname === '/api/exports/epub',
    (route) => {
      if (route.request().method() === 'POST') {
        server.queued = route.request().postDataJSON();
        return route.fulfill({ status: 201, json: { export: PREPARING } });
      }
      listed += 1;
      return route.fulfill({ json: { exports: [listed === 1 ? PREPARING : READY] } });
    },
  );
  return server;
}

test('an EPUB queued from a label turns from progress into a download', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  const server = await stubExports(page);
  await presetLocalStorage(page, { 'sfr.layout': 'list' });
  const sidebar = page.getByRole('navigation', { name: 'Feeds' });
  const labelRow = sidebar.locator('app-sidebar-collection[collection="labeled"] .label-row');
  const dialog = page.getByRole('dialog');

  await page.goto('/');
  await sidebar.getByRole('button', { name: 'Show or hide your labels' }).click();
  await labelRow.hover();
  await labelRow.getByRole('button', { name: 'Manage Labels – Work' }).click();
  await page.getByRole('menuitem', { name: 'Export' }).click();
  await dialog.getByText('EPUB', { exact: true }).click();
  await dialog.getByRole('button', { name: 'Export' }).click();
  await dialog.getByRole('link', { name: 'Open EPUB exports' }).click();

  const row = page.getByTestId('epub-export-row');
  await expect(row).toContainText('Preparing 8 of 25');
  await expect(row.getByRole('button', { name: 'Download Work' })).toHaveCount(0);

  await expect(row.getByRole('button', { name: 'Download Work' })).toBeVisible({ timeout: 10_000 });
  await expect(row).toContainText('4.2 MB');
  expect(server.queued).toEqual({ view: 'labeled', label: '3', maxAgeDays: null, maxArticles: 25 });
});
