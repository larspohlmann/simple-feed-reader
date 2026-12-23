import { expect, Locator, Page } from '@playwright/test';
import { presetLocalStorage } from './support/auth';
import { resolveColour } from './support/colour';
import {
  expectOnCapMiddle,
  measureFirstLine,
  nearWithin,
  PHONE,
  settle,
  Setup,
  Surface,
  test,
} from './support/first-line';
import { makeTag } from '../src/app/reader/testing/tag.factory';
import { boxOf, rightEdge } from './support/geometry';
import { ONE_ENTRY, stubMagazine, stubTaggedMagazine } from './support/icon-rows';

/** #2877: pills of one size match on screen, whatever they say and whichever component holds them. */
const SETUP: Setup = { theme: 'graphite', step: 100 };
const CHIP_HEIGHT = 29.5;

const expectSame = nearWithin(0.1);

const HEADER: Surface = { viewport: PHONE, stub: stubTaggedMagazine, path: '/' };

const tagChip = (page: Page): Locator => page.locator('.tagrow .chip:not(.all)').first();

/** Where the pill's text is painted, cut where an element inside the pill clips it. */
async function visibleTextSpan(pill: Locator): Promise<{ left: number; right: number }> {
  return pill.evaluate((element) => {
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    let text = walker.nextNode();
    while (text && (!text.textContent?.trim() || text.parentElement?.closest('app-icon')))
      text = walker.nextNode();
    const range = document.createRange();
    range.selectNodeContents(text!);
    const { left, right } = range.getBoundingClientRect();
    const holder = text!.parentElement!;
    if (holder === element || getComputedStyle(holder).overflowX === 'visible')
      return { left, right };
    const clip = holder.getBoundingClientRect();
    return { left: Math.max(left, clip.left), right: Math.min(right, clip.right) };
  });
}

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
  const fill = await resolveColour(chip, 'var(--accent-soft)');
  const background = await chip.evaluate((element) => getComputedStyle(element).backgroundImage);
  expect(background, 'fill').toContain(`linear-gradient(${fill}`);
  expect(background, 'rim').toContain(`${accent} 28%`);
});

test('a tag name longer than the row ends inside its chip', async ({ openSurface }) => {
  const longName = 'A tag name as long as the server takes '.repeat(3).slice(0, 100);
  const tags = [makeTag(7, longName, { icon: 'home' }), makeTag(8, 'Science', { icon: 'science' })];
  const shortPage = await openSurface(SETUP, HEADER);
  await expect(tagChip(shortPage)).toBeVisible();
  await settle(shortPage, SETUP.theme);
  const shortRow = await boxOf(shortPage.locator('.tagrow'));

  const page = await openSurface(SETUP, {
    ...HEADER,
    stub: (page) => stubMagazine(page, ONE_ENTRY, { tags }),
  });
  const chip = tagChip(page);
  const neighbour = page.locator('.tagrow .chip:not(.all)').nth(1);
  await expect(chip).toBeVisible();
  await settle(page, SETUP.theme);

  const [box, next, text, row] = await Promise.all([
    boxOf(chip),
    boxOf(neighbour),
    visibleTextSpan(chip),
    boxOf(page.locator('.tagrow')),
  ]);
  expect.soft(box.height, 'long chip height').toBeCloseTo(CHIP_HEIGHT, 1);
  expect.soft(next.height, 'neighbour height').toBeCloseTo(CHIP_HEIGHT, 1);
  expect.soft(row.height, 'row height').toBeCloseTo(shortRow.height, 1);
  expect.soft(text.left, 'text starts inside the chip').toBeGreaterThanOrEqual(box.x);
  expect.soft(text.right, 'text ends inside the chip').toBeLessThanOrEqual(box.x + box.width);
  expect.soft(await rightEdge(chip), 'chip ends before the next').toBeLessThanOrEqual(next.x);
  expectOnCapMiddle(
    await measureFirstLine({ icon: chip.locator('app-tag-glyph'), firstLine: chip }),
  );
});
