import { expect, Page, test } from '@playwright/test';
import { settleAnimations } from './support/animations';
import { STUB_PROFILE } from './support/auth';
import { entryWire, stubEntryStates, stubOneArticle, stubOneFeedReader } from './support/reader';
import { scrollPageTo } from './support/scroll';

const ENTRIES = Array.from({ length: 30 }, (_, index) => entryWire({ id: index + 1 }));
const LONG_BODY = Array.from(
  { length: 30 },
  (_, index) => `<p>Paragraph ${index + 1}. ${'Long enough to wrap on a phone. '.repeat(4)}</p>`,
).join('');

const MARK_ALL = '.corner-cluster .mark-all';
const MARK_ABOVE = '.corner-cluster .mark-above';

const EDGE = 24;
const DISC = 36;
const IN_GROUP = 8;
const BETWEEN_GROUPS = 24;
const ABOVE_PAIR = EDGE + DISC + BETWEEN_GROUPS;
const STEP = DISC + IN_GROUP;

interface DiscBox {
  left: number;
  right: number;
  bottom: number;
}

/** Each disc's distance to the viewport's left, right and bottom edges. */
async function discAt(page: Page, selector: string): Promise<DiscBox> {
  const disc = page.locator(selector);
  await expect(disc).toBeVisible();
  await settleAnimations(page.locator('html'));
  return disc.evaluate((element) => {
    const box = element.getBoundingClientRect();
    return {
      left: Math.round(box.left),
      right: Math.round(window.innerWidth - box.right),
      bottom: Math.round(window.innerHeight - box.bottom),
    };
  });
}

async function signInAs(page: Page, handedness: 'right' | 'left'): Promise<void> {
  await stubOneFeedReader(page, 'Fixture feed');
  await stubEntryStates(page, ENTRIES);
  await page.route(/\/api\/me(?:[?#]|$)/, (route) =>
    route.fulfill({ json: { ...STUB_PROFILE, preferences: { handedness } } }),
  );
}

async function openScrolledList(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.fulfill({ json: { entries: ENTRIES, nextCursor: null } }),
  );
  await page.goto('/?subscription=1');
  await expect(page.getByText('Fixture entry 1', { exact: true })).toBeVisible();
  await scrollPageTo(page, 1500);
}

async function openScrolledArticle(page: Page): Promise<void> {
  await stubOneArticle(page, entryWire({ id: 1 }), LONG_BODY);
  await page.goto('/?subscription=1');
  await page.getByText('Fixture entry 1', { exact: true }).click();
  await expect(page.locator('app-reader-view .content p').last()).toBeAttached();
  await settleAnimations(page.locator('html'));
  await scrollPageTo(page, 1200);
  // The corner actions fade on a scroll down (#2684); a reader's scroll back up shows them.
  const cornerActions = page.locator('app-reader-view .corner-actions');
  await expect(cornerActions).toHaveClass(/\bhidden\b/);
  await scrollPageTo(page, 1100);
  await expect(cornerActions).not.toHaveClass(/\bhidden\b/);
}

test.describe('The corner cluster on a phone (#2203)', () => {
  test.use({ viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });

  test('stacks the list discs in the right corner', async ({ page }) => {
    await signInAs(page, 'right');
    await openScrolledList(page);

    expect(await discAt(page, '.corner-sidebar')).toMatchObject({ right: EDGE, bottom: EDGE });
    expect(await discAt(page, 'app-entry-list app-to-top-button button')).toMatchObject({
      right: EDGE + STEP,
      bottom: EDGE,
    });
    expect(await discAt(page, MARK_ABOVE)).toMatchObject({ right: EDGE, bottom: ABOVE_PAIR });
    expect(await discAt(page, MARK_ALL)).toMatchObject({
      right: EDGE,
      bottom: ABOVE_PAIR + STEP,
    });
    await page.screenshot({ path: test.info().outputPath('list-right-handed.png') });
  });

  test('shows every list disc in its place before any scroll', async ({ page }) => {
    await signInAs(page, 'right');
    await page.route(
      (url) => url.pathname === '/api/entries',
      (route) => route.fulfill({ json: { entries: ENTRIES, nextCursor: null } }),
    );
    await page.goto('/?subscription=1');
    await expect(page.getByText('Fixture entry 1', { exact: true })).toBeVisible();

    expect(await discAt(page, 'app-entry-list app-to-top-button button')).toMatchObject({
      right: EDGE + STEP,
      bottom: EDGE,
    });
    expect(await discAt(page, MARK_ABOVE)).toMatchObject({ right: EDGE, bottom: ABOVE_PAIR });
    expect(await discAt(page, MARK_ALL)).toMatchObject({
      right: EDGE,
      bottom: ABOVE_PAIR + STEP,
    });
  });

  test('mirrors the list discs for a left-handed account', async ({ page }) => {
    await signInAs(page, 'left');
    await openScrolledList(page);

    expect(await discAt(page, '.corner-sidebar')).toMatchObject({ left: EDGE, bottom: EDGE });
    expect(await discAt(page, 'app-entry-list app-to-top-button button')).toMatchObject({
      left: EDGE + STEP,
      bottom: EDGE,
    });
    expect(await discAt(page, MARK_ABOVE)).toMatchObject({ left: EDGE, bottom: ABOVE_PAIR });
    expect(await discAt(page, MARK_ALL)).toMatchObject({
      left: EDGE,
      bottom: ABOVE_PAIR + STEP,
    });
    await page.screenshot({ path: test.info().outputPath('list-left-handed.png') });
  });

  test('stacks label, save, favourite and share over the back disc', async ({ page }) => {
    await signInAs(page, 'right');
    await openScrolledArticle(page);

    expect(await discAt(page, '.corner-back')).toMatchObject({ right: EDGE, bottom: EDGE });
    expect(await discAt(page, 'app-article-layer app-to-top-button button')).toMatchObject({
      right: EDGE + STEP,
      bottom: EDGE,
    });
    expect(await discAt(page, '.corner-share')).toMatchObject({ right: EDGE, bottom: ABOVE_PAIR });
    const [favourite, save] = ['.corner-flag >> nth=0', '.corner-flag >> nth=1'];
    expect(await discAt(page, favourite)).toMatchObject({ right: EDGE, bottom: ABOVE_PAIR + STEP });
    expect(await discAt(page, save)).toMatchObject({
      right: EDGE,
      bottom: ABOVE_PAIR + 2 * STEP,
    });
    expect(await discAt(page, '.corner-label')).toMatchObject({
      right: EDGE,
      bottom: ABOVE_PAIR + 3 * STEP,
    });
    await page.screenshot({ path: test.info().outputPath('article-right-handed.png') });

    await page.locator(favourite).tap();
    await expect(page.locator(favourite)).toHaveClass(/\bon\b/);
  });

  test('paints every disc the same grey; an active toggle keeps the accent', async ({ page }) => {
    await signInAs(page, 'right');
    await openScrolledArticle(page);
    const tone = (selector: string) =>
      page.locator(selector).evaluate((element) => getComputedStyle(element).backgroundColor);
    const favourite = '.corner-flag >> nth=0';
    const grey = await tone('.corner-back');

    for (const disc of [
      'app-article-layer app-to-top-button button',
      '.corner-share',
      favourite,
      '.corner-flag >> nth=1',
      '.corner-label',
    ]) {
      expect(await tone(disc)).toBe(grey);
    }

    await page.locator(favourite).tap();
    await expect(page.locator(favourite)).toHaveClass(/\bon\b/);
    expect(await tone(favourite)).not.toBe(grey);
  });

  test('mirrors the article discs for a left-handed account', async ({ page }) => {
    await signInAs(page, 'left');
    await openScrolledArticle(page);

    expect(await discAt(page, '.corner-back')).toMatchObject({ left: EDGE, bottom: EDGE });
    expect(await discAt(page, '.corner-share')).toMatchObject({ left: EDGE, bottom: ABOVE_PAIR });
    await page.screenshot({ path: test.info().outputPath('article-left-handed.png') });
  });
});

test.describe('The corner cluster on a touch tablet (#2203)', () => {
  test.use({ viewport: { width: 1024, height: 768 }, isMobile: true, hasTouch: true });

  test('puts mark all read where it stays, sidebar column or not', async ({ page }) => {
    await signInAs(page, 'right');
    await page.route(
      (url) => url.pathname === '/api/entries',
      (route) => route.fulfill({ json: { entries: ENTRIES, nextCursor: null } }),
    );
    await page.goto('/?subscription=1');
    await expect(page.getByText('Fixture entry 1', { exact: true })).toBeVisible();

    expect((await discAt(page, MARK_ALL)).bottom).toBe(ABOVE_PAIR + STEP);
  });
});

test.describe('The corner cluster on a short phone list (#2203)', () => {
  test.use({ viewport: { width: 375, height: 260 }, isMobile: true, hasTouch: true });

  test('drops the column where it would ride over the header, keeping the pair', async ({
    page,
  }) => {
    await signInAs(page, 'right');
    await openScrolledList(page);

    await expect(page.locator(MARK_ALL)).toBeHidden();
    expect(await discAt(page, '.corner-sidebar')).toMatchObject({ right: EDGE, bottom: EDGE });
  });
});

test.describe('The corner cluster with a mouse (#3155)', () => {
  test.use({ viewport: { width: 1280, height: 800 } });

  for (const handedness of ['right', 'left'] as const) {
    test(`stacks the list discs in the ${handedness} corner, as on touch`, async ({ page }) => {
      await signInAs(page, handedness);
      await openScrolledList(page);

      const toTop = await discAt(page, 'app-entry-list app-to-top-button button');
      expect(toTop.bottom).toBe(EDGE);
      expect(await discAt(page, MARK_ABOVE)).toEqual({ ...toTop, bottom: ABOVE_PAIR });
      expect(await discAt(page, MARK_ALL)).toEqual({ ...toTop, bottom: ABOVE_PAIR + STEP });
      expect(toTop.right < toTop.left).toBe(handedness === 'right');
      await page.screenshot({ path: test.info().outputPath(`desktop-${handedness}-handed.png`) });
    });
  }
});
