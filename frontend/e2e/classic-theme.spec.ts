import { Page, Request, expect, test } from '@playwright/test';
import { ACCOUNT_PREFERENCES, presetLocalStorage, stubAccountProfile } from './support/auth';
import { stubMagazine } from './support/icon-rows';
import { imageEntries } from './support/images';
import { entryWire } from './support/reader';
import type { MagazineStyle } from '../src/app/core/preferences/magazine-style';

/**
 * #2524: the account's theme reaches the page from the first frame, Settings offers the choice, and
 * classic's palette and type land on real renders. Every API read is stubbed, so the spec owns the
 * entries it measures.
 */
test.use({ viewport: { width: 1280, height: 900 } });

const POST = entryWire({
  id: 9,
  title: 'A short post',
  excerpt: 'A short post, in its own words.',
  titleDerived: true,
  source: 'Mastodon',
  social: { network: 'mastodon', isLiked: false, canLike: true, isOwn: false },
});

const ENTRIES = [
  ...imageEntries((id, source) => entryWire({ id, source })),
  entryWire({ id: 8, title: 'A plain entry', source: 'Golem' }),
  POST,
];

interface ListView {
  local?: Record<string, string>;
  layout?: 'magazine' | 'pane';
}

async function openList(page: Page, theme: string, view: ListView = {}): Promise<void> {
  const { local = {}, layout = 'magazine' } = view;
  await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.layout': layout, ...local });
  await stubMagazine(page, ENTRIES);
  await stubAccountProfile(page, { theme });
  await page.goto('/');
  await expect(
    page.locator(layout === 'magazine' ? '.rows.magazine' : 'app-entry-row').first(),
  ).toBeVisible();
  await page.evaluate(() => document.fonts.ready);
}

const STORY_TITLE = 'Hamburg dockworkers strike';
const STORY_SYNOPSIS =
  'Dockworkers in Hamburg walked out over pay, halting the container terminals.';

async function openTrending(
  page: Page,
  theme: string,
  magazineStyle: MagazineStyle = 'boxed',
): Promise<void> {
  await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.layout': 'magazine' });
  await stubMagazine(page, ENTRIES);
  await stubAccountProfile(page, { theme, magazineStyle });
  const lead = { ...entryWire({ id: 70, title: 'The lead article', source: 'Heise' }), shares: [] };
  await page.route(
    (url) => url.pathname === '/api/trending',
    (route) =>
      route.fulfill({
        json: {
          window: 'day',
          builtAt: '2026-11-18T08:00:00Z',
          stories: [
            {
              id: 7,
              title: STORY_TITLE,
              synopsis: STORY_SYNOPSIS,
              followed: false,
              outletCount: 1,
              viewed: false,
              shareCount: 0,
              createdAt: '2026-11-17T08:00:00Z',
              lastAddedAt: '2026-11-18T07:00:00Z',
              leadEntryId: lead.id,
              articles: [lead],
            },
          ],
        },
      }),
  );
  await page.route(
    (url) => url.pathname === '/api/trending/followed',
    (route) => route.fulfill({ json: { stories: [] } }),
  );
  await page.goto('/?view=trending&window=day');
  await expect(page.locator('app-story-headline .title')).toHaveText(STORY_TITLE);
  await page.evaluate(() => document.fonts.ready);
}

function token(page: Page, name: string): Promise<string> {
  return page.evaluate(
    (property) => getComputedStyle(document.documentElement).getPropertyValue(property).trim(),
    name,
  );
}

function bodyBackground(page: Page): Promise<string> {
  return page.evaluate(() => getComputedStyle(document.body).backgroundColor);
}

interface Style {
  weight: string;
  lineHeight: string;
  letterSpacing: string;
  size: string;
}

async function styleOf(page: Page, selector: string): Promise<Style> {
  const element = page.locator(selector).first();
  await expect(element, `${selector} is not on the page`).toBeVisible();
  return element.evaluate((node) => {
    const style = getComputedStyle(node);
    return {
      weight: style.fontWeight,
      lineHeight: style.lineHeight,
      letterSpacing: style.letterSpacing,
      size: style.fontSize,
    };
  });
}

test.describe('palette', () => {
  test('classic paints its light and dark surfaces and accent', async ({ page }) => {
    await openList(page, 'classic');
    await expect(page.locator('html')).toHaveAttribute('data-theme-name', 'classic');
    expect(await token(page, '--surface-0')).toBe('#f2ecdd');
    expect(await token(page, '--accent')).toBe('#2f6f62');

    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    expect(await token(page, '--surface-0')).toBe('#161511');
    expect(await token(page, '--accent')).toBe('#6aa998');
  });

  test('graphite leaves the attribute off and keeps its own surface', async ({ page }) => {
    await openList(page, 'graphite');
    await expect(page.locator('html')).not.toHaveAttribute('data-theme-name', /.*/);
    expect(await token(page, '--surface-0')).toBe('#f5f5f4');
  });

  test("the brightness dial takes classic's own step, not graphite's", async ({ browser }) => {
    const backgrounds: Record<string, string> = {};
    for (const theme of ['classic', 'graphite']) {
      const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
      const page = await context.newPage();
      await openList(page, theme, { local: { 'sfr.brightness.light': '-2' } });
      backgrounds[theme] = await bodyBackground(page);
      if (theme === 'classic') {
        expect(
          await token(page, '--surface-0'),
          'the step did not move classic off its base',
        ).not.toBe('#f2ecdd');
      }
      await context.close();
    }

    expect(backgrounds['classic'], "classic's light step -2").toBe('rgb(184, 179, 164)');
    expect(backgrounds['graphite'], "graphite's light step -2").toBe('rgb(186, 186, 185)');
  });
});

const ROMAN_FILE = 'fonts/literata-classic-latin-roman.woff2';
const GRAPHITE_FILE = '/fonts/inrond-soft-latin-roman.woff2';

function isClassicFaceUsable(page: Page): Promise<boolean> {
  return page.evaluate(() => document.fonts.check("16px 'Literata Classic'"));
}

const TITLES = {
  hero: 'app-magazine-block app-entry-hero .title',
  wide: 'app-magazine-block app-entry-wide .title',
  split: 'app-magazine-block app-entry-split .title',
  thumb: 'app-magazine-block app-entry-thumb .title',
  kicker: 'app-magazine-block app-entry-kicker .title:not(.post)',
};

function fontRequests(page: Page): Request[] {
  const requests: Request[] = [];
  page.on('request', (request) => {
    if (
      request.resourceType() === 'font' ||
      new URL(request.url()).pathname.startsWith('/fonts/')
    ) {
      requests.push(request);
    }
  });
  return requests;
}

test.describe('type under classic', () => {
  test('the whole app is set in Literata, titles in 600, and fonts stay on this origin', async ({
    page,
  }) => {
    const requests = fontRequests(page);
    await openList(page, 'classic');

    const family = await page.evaluate(() => getComputedStyle(document.body).fontFamily);
    expect(family).toMatch(/^"?Literata Classic"?, /);
    expect(family).toMatch(/georgia, serif$/i);

    for (const [kind, selector] of Object.entries(TITLES)) {
      const title = await styleOf(page, selector);
      expect(title.weight, `${kind} title weight`).toBe('600');
      expect(parseFloat(title.letterSpacing), `${kind} title letter-spacing`).toBeCloseTo(
        0.004 * parseFloat(title.size),
        2,
      );
    }
    expect((await styleOf(page, 'app-magazine-block .title.post')).weight).toBe('400');

    const symbols = await page.locator('aside.sidebar .material-symbols-outlined').first();
    const symbolFamily = await symbols.evaluate((node) => getComputedStyle(node).fontFamily);
    expect(symbolFamily).toContain('Material Symbols');
    expect(symbolFamily).not.toContain('Literata');

    expect(requests.length, 'classic fetched no font file').toBeGreaterThan(0);
    const origin = new URL(page.url()).origin;
    for (const request of requests) {
      expect(new URL(request.url()).origin, `font request ${request.url()}`).toBe(origin);
    }
    const roman = requests.filter((request) => request.url().endsWith(ROMAN_FILE));
    expect(roman, 'the latin roman file is requested exactly once').toHaveLength(1);
    expect((await roman[0].response())?.status(), 'the latin roman file did not load').toBe(200);
    expect(await isClassicFaceUsable(page), 'the family is declared but not usable').toBe(true);
  });
});

test.describe('the Trending story headline is a title', () => {
  test('classic sets the airy front like every other title', async ({ page }) => {
    await openTrending(page, 'classic', 'airy');
    const headline = await styleOf(page, 'app-story-headline .title');
    expect(headline.weight).toBe('600');
    expect(parseFloat(headline.letterSpacing)).toBeCloseTo(0.004 * parseFloat(headline.size), 2);
    expect(parseFloat(headline.lineHeight)).toBeCloseTo(1.34 * parseFloat(headline.size), 2);
  });

  test('classic sets the synopsis a step below the title, like every other summary', async ({
    page,
  }) => {
    await openTrending(page, 'classic');
    const headline = await styleOf(page, 'app-story-headline .title');
    const synopsis = await styleOf(page, 'app-story-title .synopsis');
    expect(parseFloat(synopsis.size)).toBeLessThan(parseFloat(headline.size));
    expect(parseFloat(synopsis.lineHeight)).toBeCloseTo(1.55 * parseFloat(synopsis.size), 2);
  });

  test("graphite keeps develop's airy headline and synopsis", async ({ page }) => {
    await openTrending(page, 'graphite', 'airy');
    const headline = await styleOf(page, 'app-story-headline .title');
    expect(headline).toMatchObject({ weight: '700', letterSpacing: 'normal' });
    expect(parseFloat(headline.lineHeight)).toBeCloseTo(1.25 * parseFloat(headline.size), 2);
    expect(await styleOf(page, 'app-story-title .synopsis')).toMatchObject({
      size: '14px',
      lineHeight: '21px',
    });
  });

  for (const [theme, weight] of [
    ['classic', '600'],
    ['graphite', '700'],
  ] as const) {
    test(`${theme} keeps the theme's weight and the boxed front's own tracking (#3096)`, async ({
      page,
    }) => {
      await openTrending(page, theme);
      const headline = await styleOf(page, 'app-story-headline .title');
      expect(headline.weight).toBe(weight);
      expect(parseFloat(headline.letterSpacing)).toBeCloseTo(-0.02 * parseFloat(headline.size), 2);
      expect(parseFloat(headline.lineHeight)).toBeCloseTo(1.15 * parseFloat(headline.size), 2);
    });
  }
});

/** The deepest descender among g, j, p, q and y at `size`, in em, in the face classic renders in. */
function descenderDepth(page: Page, size: number): Promise<number> {
  return page.evaluate((pixels) => {
    const context = document.createElement('canvas').getContext('2d')!;
    context.font = `${pixels}px ${getComputedStyle(document.body).fontFamily}`;
    return context.measureText('gjpqy').actualBoundingBoxDescent / pixels;
  }, size);
}

/** Room below the baseline of `selector`'s text, down to the nearest box that clips it vertically. */
function roomBelowBaseline(page: Page, selector: string): Promise<{ room: number; size: number }> {
  return page
    .locator(selector)
    .first()
    .evaluate((element) => {
      const marker = document.createElement('span');
      marker.style.cssText = 'display: inline-block; width: 0; height: 0;';
      element.append(marker);
      const baseline = marker.getBoundingClientRect().bottom;
      marker.remove();
      let clipBottom = Infinity;
      for (let node: Element | null = element; node; node = node.parentElement) {
        if (getComputedStyle(node).overflowY === 'visible') continue;
        clipBottom = node.getBoundingClientRect().top + node.clientTop + node.clientHeight;
        break;
      }
      return { room: clipBottom - baseline, size: parseFloat(getComputedStyle(element).fontSize) };
    });
}

test.describe('descenders under classic', () => {
  test("a one-line title's clipping box leaves room for the deepest descender", async ({
    page,
  }) => {
    await openTrending(page, 'classic');
    await expect(page.locator('app-list-header h2')).toContainText('g');
    await page.evaluate(() => document.fonts.ready);
    expect(
      await isClassicFaceUsable(page),
      'Literata did not load, so the depth would be a fallback face',
    ).toBe(true);
    const { room, size } = await roomBelowBaseline(page, 'app-list-header h2');
    const depth = await descenderDepth(page, size);
    expect(depth, 'the descender depth is implausibly shallow').toBeGreaterThan(0.2);
    expect(room, 'the list header cuts a descender').toBeGreaterThanOrEqual(depth * size);
  });
});

async function expectInrondPreload(page: Page): Promise<void> {
  const preloads = page.locator('link[rel="preload"][as="font"]');
  await expect(preloads).toHaveCount(1);
  const href = new URL(await preloads.evaluate((link) => (link as HTMLLinkElement).href));
  expect(href.origin).toBe(new URL(page.url()).origin);
  expect(href.pathname).toBe(GRAPHITE_FILE);
}

test.describe('type under graphite', () => {
  test('requests only the Inrond preload, and keeps every recorded literal', async ({ page }) => {
    const requests = fontRequests(page);
    await openList(page, 'graphite');

    expect(
      requests
        .map((request) => new URL(request.url()).pathname)
        .filter((path) => path.startsWith('/fonts/')),
    ).toEqual([GRAPHITE_FILE]);
    await expectInrondPreload(page);

    const literal = async (selector: string, expected: Partial<Style>) =>
      expect(await styleOf(page, selector), selector).toMatchObject(expected);
    await literal(TITLES.hero, { weight: '500', lineHeight: '31.2px', letterSpacing: 'normal' });
    await literal(TITLES.split, { weight: '500', lineHeight: '20.25px', letterSpacing: 'normal' });
    await literal(TITLES.thumb, { weight: '500', lineHeight: '20.25px', letterSpacing: 'normal' });
    await literal(TITLES.wide, { weight: '500', lineHeight: '23.4px', letterSpacing: 'normal' });
    await literal(TITLES.kicker, { weight: '500', lineHeight: '27px', letterSpacing: 'normal' });
    await literal('app-magazine-block app-entry-hero .dek', { lineHeight: '22.5px' });
    await literal('app-magazine-block app-entry-split .dek', { lineHeight: '19.5px' });
    await literal('app-magazine-block app-entry-kicker .dek', { lineHeight: '18.2px' });
    await literal('app-reader-header .brand .name', { weight: '700' });
    expect(
      await page
        .locator('aside.sidebar .count')
        .first()
        .evaluate((node) => getComputedStyle(node).fontVariantNumeric),
    ).toBe('tabular-nums');
  });

  test('keeps the list row literals', async ({ page }) => {
    await openList(page, 'graphite', { layout: 'pane' });

    const title = await styleOf(page, 'app-entry-row .title');
    expect(title).toMatchObject({
      weight: '500',
      lineHeight: '18.75px',
      letterSpacing: 'normal',
    });
    expect((await styleOf(page, 'app-entry-row .snippet')).lineHeight).toBe('19.5px');
  });
});

test.describe('first paint', () => {
  test('the attribute and the font preload are there before the account answers', async ({
    page,
  }) => {
    let release!: () => void;
    const held = new Promise<void>((resolve) => (release = resolve));
    await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.themeName': 'classic' });
    await page.addInitScript(() => {
      const seen = { atAppRoot: null as string | null, atDomContentLoaded: null as string | null };
      Object.assign(window, { seenThemeName: seen });
      const attribute = () => document.documentElement.getAttribute('data-theme-name') ?? 'absent';
      new MutationObserver((_records, observer) => {
        if (!document.querySelector('app-root')) return;
        seen.atAppRoot = attribute();
        observer.disconnect();
      }).observe(document, { childList: true, subtree: true });
      document.addEventListener('DOMContentLoaded', () => {
        seen.atDomContentLoaded = attribute();
      });
    });
    const requests = fontRequests(page);
    await stubMagazine(page, ENTRIES);
    await stubAccountProfile(page, { theme: 'classic' }, { release: held });

    await page.goto('/', { waitUntil: 'domcontentloaded' });

    const seen = await page.evaluate(
      () => (window as unknown as { seenThemeName: Record<string, string | null> }).seenThemeName,
    );
    expect(seen['atAppRoot'], 'the attribute was missing when <app-root> was parsed').toBe(
      'classic',
    );
    expect(seen['atDomContentLoaded'], 'the attribute was missing at DOMContentLoaded').toBe(
      'classic',
    );
    const preloadHref = await page
      .locator('link[rel="preload"][as="font"][type="font/woff2"]')
      .evaluate((link) => (link as HTMLLinkElement).href);
    release();
    await expect(page.locator('.rows.magazine')).toBeVisible();
    await page.evaluate(() => document.fonts.ready);

    const roman = requests.filter((request) => request.url().endsWith(ROMAN_FILE));
    expect(roman, 'the preload and the stylesheet fetch the file once, not twice').toHaveLength(1);
    expect(roman[0].url(), 'the preload names another URL than the stylesheet').toBe(preloadHref);
    expect((await roman[0].response())?.status()).toBe(200);
    expect(await isClassicFaceUsable(page)).toBe(true);
  });

  test('a cached name that is not a theme paints graphite', async ({ page }) => {
    await presetLocalStorage(page, { 'sfr.themeName': 'sepia' });
    await page.goto('/login');

    await expect(page.locator('html')).toHaveAttribute('data-theme', /light|dark/);
    await expect(page.locator('html')).not.toHaveAttribute('data-theme-name', /.*/);
    await expectInrondPreload(page);
  });
});

test.describe('switching and signing out', () => {
  test('picking Classic in Settings paints it without a reload, and signing out clears it', async ({
    page,
  }) => {
    const patches: unknown[] = [];
    await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.layout': 'magazine' });
    await stubMagazine(page, ENTRIES);
    await stubAccountProfile(page, { theme: 'graphite' });
    await page.route(
      (url) => url.pathname === '/api/me/preferences',
      async (route) => {
        if (route.request().method() !== 'PATCH') return route.fallback();
        patches.push(route.request().postDataJSON());
        await route.fulfill({ json: { ...ACCOUNT_PREFERENCES, theme: 'classic' } });
      },
    );
    await page.goto('/settings/preferences');

    await expect(page.locator('html')).not.toHaveAttribute('data-theme-name', /.*/);
    await page
      .getByRole('group', { name: 'Theme' })
      .getByRole('button', { name: 'Classic' })
      .click();

    await expect(page.locator('html')).toHaveAttribute('data-theme-name', 'classic');
    expect(patches).toEqual([{ theme: 'classic' }]);

    await page
      .getByRole('navigation', { name: 'Settings' })
      .getByRole('button', { name: 'Info' })
      .click();
    await page.getByRole('link', { name: 'Account' }).click();
    await page.getByRole('button', { name: 'Sign out' }).click();

    await expect(page).toHaveURL(/\/login/);
    await expect(page.locator('html')).not.toHaveAttribute('data-theme-name', /.*/);
    expect(await page.evaluate(() => localStorage.getItem('sfr.themeName'))).toBeNull();
  });
});

test.describe('a session that ends by a 401', () => {
  test('lands on /login in graphite and loads no font there', async ({ page }) => {
    const fontsAfterRedirect: string[] = [];
    page.on('request', (request) => {
      const path = new URL(request.url()).pathname;
      if (path.startsWith('/fonts/') && new URL(page.url()).pathname === '/login') {
        fontsAfterRedirect.push(path);
      }
    });
    await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.themeName': 'classic' });
    await stubMagazine(page, ENTRIES);
    await page.route(
      (url) => url.pathname === '/api/me',
      (route) => route.fulfill({ status: 401, json: { title: 'Unauthorized' } }),
    );

    await page.goto('/');

    await expect(page).toHaveURL(/\/login/);
    await expect(page.locator('input[type=email]')).toBeVisible();
    await page.evaluate(() => document.fonts.ready);
    await expect(page.locator('html')).not.toHaveAttribute('data-theme-name', /.*/);
    expect(await page.evaluate(() => localStorage.getItem('sfr.themeName'))).toBeNull();
    expect(fontsAfterRedirect).toEqual([]);
  });
});
