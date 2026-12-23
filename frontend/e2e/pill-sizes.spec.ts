import { expect, Locator, Page } from '@playwright/test';
import { presetLocalStorage } from './support/auth';
import { resolveColour } from './support/colour';
import { nearWithin, PHONE, settle, Setup, Surface, test } from './support/first-line';
import { boxOf } from './support/geometry';
import { stubTaggedMagazine } from './support/icon-rows';

/** #2877: pills of one size match on screen, whatever they say and whichever component holds them. */
const SETUP: Setup = { theme: 'graphite', step: 100 };
const CHIP_HEIGHT = 29.5;

const expectSame = nearWithin(0.1);

const HEADER: Surface = { viewport: PHONE, stub: stubTaggedMagazine, path: '/' };

const tagChip = (page: Page): Locator => page.locator('.tagrow .chip:not(.all)').first();

/** Goes offline by itself once its requests have failed for a minute of the page's clock. */
async function loseConnection(page: Page): Promise<void> {
  await page.route('**/api/**', (route) => route.abort('internetdisconnected'));
  await page.context().setOffline(true);
  await page.clock.fastForward('01:05');
}

test('the Offline pill is as tall as the tag chip beside it', async ({ openSurface }) => {
  const page = await openSurface(SETUP, {
    ...HEADER,
    stub: async (page) => {
      await page.clock.install({ time: new Date('2026-11-24T12:00:00Z') });
      await presetLocalStorage(page, { 'sfr.user.1.offlineMode': 'automatic' });
      await stubTaggedMagazine(page);
      await page.route('**/api/health', (route) => route.fulfill({ json: { status: 'ok' } }));
    },
  });
  await expect(tagChip(page)).toBeVisible();
  await loseConnection(page);
  const offline = page.locator('app-offline-pill button');
  await expect(offline).toBeVisible();
  await settle(page, SETUP.theme);

  expectSame((await boxOf(tagChip(page))).height, CHIP_HEIGHT, 'tag chip height');
  expectSame((await boxOf(offline)).height, CHIP_HEIGHT, 'Offline pill height');
});

test('selecting a tag chip moves nothing', async ({ openSurface }) => {
  const page = await openSurface(SETUP, HEADER);
  const chip = tagChip(page);
  await expect(chip).toBeVisible();
  await settle(page, SETUP.theme);
  const before = await boxOf(chip);

  await chip.click();
  await expect(chip).toHaveCSS('color', await resolveColour(chip, 'var(--accent)'));

  const after = await boxOf(chip);
  expectSame(after.width, before.width, 'width');
  expectSame(after.height, before.height, 'height');
});

test('a link pill has its tone, not the link colour', async ({ openSurface }) => {
  const page = await openSurface(SETUP, HEADER);
  const chip = tagChip(page);
  await expect(chip).toBeVisible();
  await settle(page, SETUP.theme);

  await expect(chip).toHaveCSS('color', await resolveColour(chip, 'var(--text-secondary)'));
});

test('a selected chip has the accent rim, fill and text', async ({ openSurface }) => {
  const page = await openSurface(SETUP, { ...HEADER, path: '/?tag=7' });
  const chip = tagChip(page);
  await expect(chip).toBeVisible();
  await settle(page, SETUP.theme);

  const accent = await resolveColour(chip, 'var(--accent)');
  await expect(chip).toHaveCSS('color', accent);
  expect(await resolveColour(chip, 'var(--rim-base)'), 'rim').toBe(accent);
  const fill = await resolveColour(chip, 'var(--accent-soft)');
  const background = await chip.evaluate((element) => getComputedStyle(element).backgroundImage);
  expect(background, 'fill').toContain(fill);
});
