import { expect, Locator, Page } from '@playwright/test';
import { DESKTOP, measureFirstLine, settle, Setup, Surface, test } from './support/first-line';
import { entryWire } from './support/reader';
import { makeTag } from '../src/app/reader/testing/tag.factory';
import {
  MAGAZINE,
  ONE_ENTRY,
  ORGANISE,
  POST,
  stubArticle,
  stubMagazine,
} from './support/icon-rows';

/**
 * #2612: a `box()` row trims its text to cap and baseline and pads the lead space all round, so the text
 * centres on the row in any font and the row keeps the height it had untrimmed.
 */
const CENTRE_TOLERANCE = 0.25;
const HEIGHT_TOLERANCE = 0.1;

const SETUPS: Setup[] = [
  { theme: 'graphite', step: 100 },
  { theme: 'graphite', step: 150 },
  { theme: 'classic', step: 100 },
  { theme: 'classic', step: 150 },
];

const PAYWALLED_BODY = {
  status: 'ok',
  url: 'https://news.invalid/story',
  title: 'The story',
  byline: null,
  siteName: 'news.invalid',
  contentHtml: '<p>The free preview.</p>',
  excerpt: null,
  paywalled: true,
  originalHero: null,
  extractedAt: '2026-11-24T10:00:00+00:00',
};

const WARNING: Surface = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubArticle(page, { post: { ...POST, comments: null } });
    await page.route(
      (url) => url.pathname === '/api/entries/1/reader',
      (route) => route.fulfill({ json: PAYWALLED_BODY }),
    );
  },
  path: '/?subscription=1&entry=1',
};

/** The row's height as it renders, then with the text untrimmed and the row padded by `inset` only. */
async function measureHeights(
  row: Locator,
  text: string,
  inset: string,
): Promise<{ trimmed: number; untrimmed: number }> {
  const trimmed = (await row.boundingBox())!.height;
  const untrimmed = await row.evaluate(
    (element, { textSelector, blockInset }) => {
      const style = document.createElement('style');
      const rowSelector = `[data-untrim-row]`;
      element.setAttribute('data-untrim-row', '');
      const texts = textSelector
        .split(',')
        .map((selector) => `${rowSelector} ${selector.trim()}`)
        .join(', ');
      style.textContent = `${rowSelector} { padding-block: ${blockInset} !important; } ${texts} { text-box: none !important; }`;
      document.head.append(style);
      const height = element.getBoundingClientRect().height;
      style.remove();
      element.removeAttribute('data-untrim-row');
      return height;
    },
    { textSelector: text, blockInset: inset },
  );
  return { trimmed, untrimmed };
}

for (const setup of SETUPS) {
  test.describe(`a box() row's text, ${setup.theme} at ${setup.step}%`, () => {
    test('a tag pill centres its name on the pill and keeps its height', async ({
      openSurface,
    }) => {
      const page = await openSurface(setup, MAGAZINE);
      const pill = page.locator('app-entry-pills a.pill:has(app-tag-glyph)').first();
      await expect(pill).toBeVisible();
      await settle(page, setup.theme);

      const { capMiddle } = await measureFirstLine({
        icon: pill.locator('app-tag-glyph'),
        firstLine: pill.locator('.name'),
      });
      const box = (await pill.boundingBox())!;
      const label = `${setup.theme} at ${setup.step}%`;
      expect(
        Math.abs(capMiddle - (box.y + box.height / 2)),
        `${label}: the name's cap middle ${capMiddle} against the pill centre ${box.y + box.height / 2}`,
      ).toBeLessThanOrEqual(CENTRE_TOLERANCE);

      const { trimmed, untrimmed } = await measureHeights(pill, '> .name', 'var(--space-0)');
      expect(
        Math.abs(trimmed - untrimmed),
        `${label}: pill height ${trimmed} against untrimmed ${untrimmed}`,
      ).toBeLessThanOrEqual(HEIGHT_TOLERANCE);
    });

    test('a warning box keeps its height', async ({ openSurface }) => {
      const page = await openSurface(setup, WARNING);
      const box = page.locator('app-paywall-notice app-warning-box');
      await expect(box.locator('.warning-text')).toBeVisible();
      await settle(page, setup.theme);

      const { trimmed, untrimmed } = await measureHeights(
        box,
        '> .warning-text, > .hint-text',
        'var(--space-3)',
      );
      expect(
        Math.abs(trimmed - untrimmed),
        `${setup.theme} at ${setup.step}%: warning box height ${trimmed} against untrimmed ${untrimmed}`,
      ).toBeLessThanOrEqual(HEIGHT_TOLERANCE);
    });
  });
}

const LONG_TAG_NAME =
  'A tag name long enough that its pill must cut it short with an ellipsis, psylocybin';

const ASCENDERS_AND_DESCENDERS = [makeTag(9, 'Stuff', { icon: 'home' })];

const ALL_PILLS: Surface = {
  ...MAGAZINE,
  stub: (page) =>
    stubMagazine(
      page,
      [
        entryWire({
          id: 1,
          title: 'One',
          source: 'Heise',
          isFavorite: true,
          labels: [{ id: 1, name: 'Read later' }],
          savedSearches: [{ id: 1, slug: 'psylocybin', term: 'psylocybin' }],
        }),
      ],
      { tags: ASCENDERS_AND_DESCENDERS },
    ),
};

const LONG_NAME_MAGAZINE: Surface = {
  ...MAGAZINE,
  stub: (page) => stubMagazine(page, ONE_ENTRY, { tags: [makeTag(9, LONG_TAG_NAME)] }),
};

const TRIMMED_SURFACES: [string, Surface, (page: Page) => Promise<void>][] = [
  [
    'the entry pills',
    ALL_PILLS,
    async (page) => {
      for (const pill of ['.pill:has(app-tag-glyph)', '.pill.saved-search', '.pill.label']) {
        await expect(page.locator(`app-entry-pills ${pill} .name`).first()).toBeVisible();
      }
    },
  ],
  [
    'the organise page',
    ORGANISE,
    async (page) => {
      await page.getByRole('button', { name: 'Expand all' }).click();
      await expect(page.locator('app-organise-feed-row .pill .name').first()).toBeVisible();
    },
  ],
];

test.describe('trimmed text clips inline only', () => {
  const setup: Setup = { theme: 'classic', step: 100 };

  for (const [name, surface, open] of TRIMMED_SURFACES) {
    test(`no trimmed element on ${name} clips vertically, so ascenders and descenders show`, async ({
      openSurface,
    }) => {
      const page = await openSurface(setup, surface);
      await open(page);
      await settle(page, setup.theme);

      const clipped = await page.evaluate(() =>
        [...document.querySelectorAll('*')]
          .filter((element) => {
            const style = getComputedStyle(element);
            return style.textBoxTrim !== 'none' && style.overflowY !== 'visible';
          })
          .map((element) => `${element.tagName.toLowerCase()}.${element.className}`),
      );
      expect(clipped, 'trimmed elements with a vertical clip').toEqual([]);
    });
  }

  test('a long tag name still truncates', async ({ openSurface }) => {
    const page = await openSurface(setup, LONG_NAME_MAGAZINE);
    const name = page.locator('app-entry-pills a.pill:has(app-tag-glyph) .name').first();
    await expect(name).toBeVisible();
    await settle(page, setup.theme);

    const { scrollWidth, clientWidth } = await name.evaluate((element) => ({
      scrollWidth: element.scrollWidth,
      clientWidth: element.clientWidth,
    }));
    expect(scrollWidth, 'the name is wider than its box').toBeGreaterThan(clientWidth);
  });
});
