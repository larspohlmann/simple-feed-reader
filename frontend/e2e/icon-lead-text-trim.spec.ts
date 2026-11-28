import { expect, Locator } from '@playwright/test';
import { DESKTOP, measureFirstLine, settle, Setup, Surface, test } from './support/first-line';
import { centreY } from './support/geometry';
import { makeTag } from '../src/app/reader/testing/tag.factory';
import {
  COUNTED_ENTRY,
  MAGAZINE,
  ONE_ENTRY,
  PAYWALLED_BODY,
  POST,
  stubArticle,
  stubMagazine,
} from './support/icon-rows';

/**
 * #2612: every text beside an icon-lead slot is trimmed to cap and baseline and gets its half-leading
 * back as margin, so its cap centres where its line box did and the row keeps its untrimmed height.
 */
const CENTRE_TOLERANCE = 0.25;
const HEIGHT_TOLERANCE = 0.1;
const GLYPH_TOLERANCE = 0.1;

const SETUPS: Setup[] = [
  { theme: 'graphite', step: 100 },
  { theme: 'graphite', step: 150 },
  { theme: 'classic', step: 100 },
  { theme: 'classic', step: 150 },
];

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

/** The row's height as it renders, then with its texts untrimmed and their margins gone. */
async function measureHeights(
  row: Locator,
  text: string,
): Promise<{ trimmed: number; untrimmed: number }> {
  const trimmed = (await row.boundingBox())!.height;
  const untrimmed = await row.evaluate((element, textSelector) => {
    const style = document.createElement('style');
    const rowSelector = '[data-untrim-row]';
    element.setAttribute('data-untrim-row', '');
    const texts = textSelector
      .split(',')
      .map((selector) => `${rowSelector} ${selector.trim()}`)
      .join(', ');
    style.textContent = `${texts} { text-box: none !important; margin-block: 0 !important; }`;
    document.head.append(style);
    const height = element.getBoundingClientRect().height;
    style.remove();
    element.removeAttribute('data-untrim-row');
    return height;
  }, text);
  return { trimmed, untrimmed };
}

const LIKES: Surface = { ...MAGAZINE, stub: (page) => stubMagazine(page, [COUNTED_ENTRY]) };

const DISCOVER: Surface = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await page.route('**/api/catalog', (route) =>
      route.fulfill({
        json: {
          categories: [
            {
              id: 1,
              name: 'Science',
              icon: 'memory',
              color: '#3b82f6',
              feeds: [{ id: 100, title: 'A feed', description: 'A feed', subscribed: false }],
            },
          ],
        },
      }),
    );
  },
  path: '/discover',
};

for (const setup of SETUPS) {
  test.describe(`an icon-lead text, ${setup.theme} at ${setup.step}%`, () => {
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

      const { trimmed, untrimmed } = await measureHeights(pill, '> .name');
      expect(
        Math.abs(trimmed - untrimmed),
        `${label}: pill height ${trimmed} against untrimmed ${untrimmed}`,
      ).toBeLessThanOrEqual(HEIGHT_TOLERANCE);
    });

    test('a like count puts its thumb level with the star and keeps its height', async ({
      openSurface,
    }) => {
      const page = await openSurface(setup, LIKES);
      const like = page.locator('app-entry-like button').first();
      await expect(like.locator('.count')).toBeVisible();
      await settle(page, setup.theme);

      const actions = page.locator('app-entry-actions').first();
      const [thumb, star] = await Promise.all([
        centreY(like.locator('app-icon')),
        centreY(actions.locator('app-icon').filter({ hasText: /^star$/ })),
      ]);
      const label = `${setup.theme} at ${setup.step}%`;
      expect(
        Math.abs(thumb - star),
        `${label}: the thumb centre ${thumb} against the star centre ${star}`,
      ).toBeLessThanOrEqual(GLYPH_TOLERANCE);

      const { trimmed, untrimmed } = await measureHeights(like, '> .count');
      expect(
        Math.abs(trimmed - untrimmed),
        `${label}: like row height ${trimmed} against untrimmed ${untrimmed}`,
      ).toBeLessThanOrEqual(HEIGHT_TOLERANCE);
    });

    test('a discover category title centres its cap on the action buttons', async ({
      openSurface,
    }) => {
      const page = await openSurface(setup, DISCOVER);
      const head = page.locator('.cat-head').first();
      await expect(head.locator('.cat-act button').first()).toBeVisible();
      await settle(page, setup.theme);

      const [{ capMiddle }, action] = await Promise.all([
        measureFirstLine({ icon: head.locator('.cat-ico'), firstLine: head.locator('h2') }),
        centreY(head.locator('.cat-act button').first()),
      ]);
      expect(
        Math.abs(capMiddle - action),
        `${setup.theme} at ${setup.step}%: the title's cap middle ${capMiddle} against the action centre ${action}`,
      ).toBeLessThanOrEqual(CENTRE_TOLERANCE);
    });

    test('a warning box keeps its height', async ({ openSurface }) => {
      const page = await openSurface(setup, WARNING);
      const box = page.locator('app-paywall-notice app-warning-box');
      await expect(box.locator('.warning-text')).toBeVisible();
      await settle(page, setup.theme);

      const { trimmed, untrimmed } = await measureHeights(box, '> .warning-text, > .hint-text');
      expect(
        Math.abs(trimmed - untrimmed),
        `${setup.theme} at ${setup.step}%: warning box height ${trimmed} against untrimmed ${untrimmed}`,
      ).toBeLessThanOrEqual(HEIGHT_TOLERANCE);
    });
  });
}

const LONG_TAG_NAME =
  'A tag name long enough that its pill must cut it short with an ellipsis, psylocybin';

const LONG_NAME_MAGAZINE: Surface = {
  ...MAGAZINE,
  stub: (page) => stubMagazine(page, ONE_ENTRY, { tags: [makeTag(9, LONG_TAG_NAME)] }),
};

test.describe('a trimmed text clips inline only', () => {
  const setup: Setup = { theme: 'classic', step: 100 };

  test('a long tag name still truncates', async ({ openSurface }) => {
    const page = await openSurface(setup, LONG_NAME_MAGAZINE);
    const name = page.locator('app-entry-pills a.pill:has(app-tag-glyph) .name').first();
    await expect(name).toBeVisible();
    await settle(page, setup.theme);

    const clip = await name.evaluate((element) => {
      const style = getComputedStyle(element);
      const pill = element.parentElement!.getBoundingClientRect();
      const pillStyle = getComputedStyle(element.parentElement!);
      return {
        overflowX: style.overflowX,
        textOverflow: style.textOverflow,
        wider: element.scrollWidth > element.clientWidth,
        spill:
          element.getBoundingClientRect().right -
          (pill.right -
            parseFloat(pillStyle.paddingRight) -
            parseFloat(pillStyle.borderRightWidth)),
      };
    });
    expect(clip.wider, 'the name is wider than its box').toBe(true);
    expect(clip.overflowX, 'the name clips inline').not.toBe('visible');
    expect(clip.textOverflow, 'the cut shows an ellipsis').toBe('ellipsis');
    expect(clip.spill, 'the name ends inside the pill').toBeLessThanOrEqual(0.5);
  });
});
