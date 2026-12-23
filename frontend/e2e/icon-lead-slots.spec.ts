import { expect, Page } from '@playwright/test';
import type { EntryDto } from '../src/app/reader/models';
import { DESKTOP, expectNear, PHONE, settle, Setup, Surface, test } from './support/first-line';
import {
  COUNTED_ENTRY,
  MAGAZINE,
  openArticle,
  openTagPicker,
  ONE_ENTRY,
  ORGANISE,
  SCORED_ARTICLE,
  stubMagazine,
  stubSuggestedTags,
  UNLIKABLE_ENTRY,
} from './support/icon-rows';
import { findLeadSlots } from './support/lead-slots';
import { entryWire, stubOneFeedReader } from './support/reader';
import { makeTag } from '../src/app/reader/testing/tag.factory';
import { MENU_FINE, openAccountMenu } from './support/menu-rows';
import { AI_CONNECTION, GMAIL_HINT, HEALTH_DIALOG } from './support/settings-rows';

/**
 * #2563, #2612: every icon-lead slot keeps its cap strut, or drops it when `alone()` marks it, and every
 * trimmed text is a block that clips only inline. Slots are found by their strut rule, so a surface
 * needs no list of its rows.
 */
const SETUP: Setup = { theme: 'graphite', step: 100 };

interface SlotSurface extends Surface {
  name: string;
  open: (page: Page) => Promise<void>;
  /** Slots the surface must show, so it cannot quietly lose its rows. */
  expected: string[];
}

const LIKED_AND_UNLIKABLE: EntryDto[] = [
  COUNTED_ENTRY,
  { ...UNLIKABLE_ENTRY, id: 2, title: 'Two' },
];

const ALL_PILLS_ENTRY = entryWire({
  id: 1,
  title: 'One',
  source: 'Heise',
  isFavorite: true,
  labels: [{ id: 1, name: 'Read later', color: null, icon: null }],
  savedSearches: [{ id: 1, slug: 'psylocybin', term: 'psylocybin' }],
});

const SURFACES: SlotSurface[] = [
  {
    name: 'the article',
    ...SCORED_ARTICLE,
    open: openArticle,
    expected: [
      '.byline > app-avatar',
      'app-social-counts-row .count > app-icon',
      '.reply > app-icon',
    ],
  },
  {
    name: 'the list',
    ...MAGAZINE,
    stub: (page) => stubMagazine(page, LIKED_AND_UNLIKABLE),
    open: async (page) => {
      await expect(page.locator('app-entry-like .likes')).toBeVisible();
      await expect(page.locator('app-entry-like button')).toBeVisible();
    },
    expected: [
      'app-entry-like button > app-icon',
      'app-entry-like .likes > app-icon',
      'app-entry-meta .comments > app-icon',
    ],
  },
  {
    name: 'the entry pills',
    ...MAGAZINE,
    stub: (page) =>
      stubMagazine(page, [ALL_PILLS_ENTRY], { tags: [makeTag(9, 'Stuff', { icon: 'home' })] }),
    open: async (page) => {
      for (const pill of ['.pill:has(app-tag-glyph)', '.pill.saved-search', '.pill.label']) {
        await expect(page.locator(`app-entry-pills ${pill} .name`).first()).toBeVisible();
      }
    },
    expected: ['app-entry-pills .pill > app-tag-glyph'],
  },
  {
    name: 'organise',
    ...ORGANISE,
    open: async (page) => {
      await page.getByRole('button', { name: 'Expand all' }).click();
      await expect(page.locator('app-organise-feed-row .pill .name').first()).toBeVisible();
    },
    expected: ['button.sm > app-icon', 'app-organise-feed-row .pill > app-tag-glyph'],
  },
  {
    name: 'organise health',
    ...ORGANISE,
    stub: (page) => stubMagazine(page, ONE_ENTRY, { status: 'gone' }),
    open: async (page) => {
      await page.locator('.health-card .health-head').click();
      await expect(page.locator('[data-test=unsubscribe] button')).toBeVisible();
    },
    expected: ['button.sm > app-icon.alone'],
  },
  { name: 'the health error dialog', ...HEALTH_DIALOG, expected: ['.hero > .hero-icon'] },
  {
    name: 'the AI model in use',
    ...AI_CONNECTION,
    expected: ['.status > .mark', '.choice > .mark'],
  },
  { name: 'the Gmail hint', ...GMAIL_HINT, expected: ['.gmail-hint > app-icon'] },
  {
    name: 'the list header',
    viewport: PHONE,
    stub: (page) => stubOneFeedReader(page, 'Design feeds'),
    path: '/?subscription=1',
    open: (page) => expect(page.locator('.list-header .list-action').first()).toBeVisible(),
    expected: ['.list-action > app-icon'],
  },
  {
    name: 'the account menu',
    ...MENU_FINE,
    open: async (page) => {
      await openAccountMenu(page);
    },
    expected: [],
  },
  {
    name: 'the tag picker',
    ...MAGAZINE,
    stub: stubSuggestedTags,
    open: async (page) => {
      await openTagPicker(page);
      await expect(page.locator('app-tag-picker .suggestions button').first()).toBeVisible();
    },
    expected: ['.suggestion > app-tag-glyph'],
  },
];

/** An element `text-box` trims, as it renders. */
interface TrimmedReport {
  name: string;
  display: string;
  overflowY: string;
}

/** Every element on the page whose `text-box` trims it. */
async function findTrimmedTexts(page: Page): Promise<TrimmedReport[]> {
  return page.evaluate(() =>
    [...document.querySelectorAll('*')]
      .map((element) => ({ element, style: getComputedStyle(element) }))
      .filter(({ style }) => style.textBoxTrim !== 'none')
      .filter(({ element }) => element.getClientRects().length > 0)
      .map(({ element, style }) => ({
        name: [element.tagName.toLowerCase(), ...element.classList].join('.'),
        display: style.display,
        overflowY: style.overflowY,
      })),
  );
}

const POINTERS = [
  { pointer: 'fine', viewport: DESKTOP, touch: false },
  { pointer: 'coarse', viewport: PHONE, touch: true },
];

for (const surface of SURFACES) {
  for (const { pointer, viewport, touch } of POINTERS) {
    test(`every icon-lead slot and trimmed text on ${surface.name}, ${pointer}, holds`, async ({
      openSurface,
    }) => {
      const page = await openSurface(SETUP, { ...surface, viewport, touch });
      await surface.open(page);
      await settle(page, SETUP.theme);

      const slots = await findLeadSlots(page, surface.expected);

      expect(slots.length, 'slots found').toBeGreaterThan(0);
      for (const selector of surface.expected) {
        expect(
          slots.some((slot) => slot.expected.includes(selector)),
          `${selector} reported`,
        ).toBe(true);
        if (selector.includes('.alone')) {
          expect(
            slots.filter((slot) => slot.expected.includes(selector)).every((slot) => slot.alone),
            `${selector} marked alone`,
          ).toBe(true);
        }
      }
      for (const slot of slots) {
        if (slot.alone) {
          expect(slot.strutContent, `${slot.selector} alone drops its strut`).toBe('none');
          expect(slot.alignSelf, `${slot.selector} alone`).toBe('center');
          continue;
        }
        expect(slot.strutContent, `${slot.selector} keeps its strut`).not.toBe('none');
        expect(slot.capHeight, `${slot.selector} cap`).toBeGreaterThan(0);
        expectNear(slot.strutBlockSize, slot.capHeight, `${slot.selector} strut against the cap`);
        expect(slot.display, `${slot.selector} display`).toBe('flex');
        if (slot.hasText) expect(slot.alignSelf, `${slot.selector} align-self`).toBe('baseline');
      }

      const trimmed = await findTrimmedTexts(page);
      expect(trimmed.length, 'trimmed texts found').toBeGreaterThan(0);
      for (const text of trimmed) {
        expect(text.overflowY, `${text.name} trimmed, so it clips inline only`).toBe('visible');
        expect(text.display, `${text.name} trimmed, so a block the trim reaches`).not.toMatch(
          /flex|grid/,
        );
      }
    });
  }
}
