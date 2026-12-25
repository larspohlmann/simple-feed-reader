import { expect, Locator, Page, test } from '@playwright/test';
import type { SubscriptionDto } from '../src/app/reader/models';
import type { FollowedStoriesResponseDto } from '../src/app/reader/trending/trending.models';
import { makeTag } from '../src/app/reader/testing/tag.factory';
import { aLabelTally, labelTallies } from '../src/testing/label-testing';
import { aSubscription } from '../src/testing/subscription-testing';
import { aFollowedStoryWire } from '../src/testing/entry-testing';
import { ACCOUNT_PREFERENCES, presetLocalStorage, stubAccountProfile } from './support/auth';
import { expectNear, measureToken, nearWithin } from './support/first-line';
import {
  savedSearchWire,
  stubFeatureCounts,
  stubOneFeedReader,
  subscriptionsJson,
} from './support/reader';

/**
 * #2593: the sidebar's views stand in two groups whose rows share one regular-weight look, one counter
 * column and indented sublists, boxed and airy alike. Every read is stubbed.
 */
type SidebarStyle = 'boxed' | 'airy';

const NEWS = makeTag(1, 'News', { position: 0 });
const SUBSCRIPTIONS: SubscriptionDto[] = [
  aSubscription({ id: 1, title: 'The Verge', unreadCount: 1204, entryCount: 1204, tags: [NEWS] }),
];

const LABELS = labelTallies({
  labels: [aLabelTally({ name: 'Read later', favoriteCount: 1, articleCount: 1, unreadCount: 1 })],
  unlabeled: { favoriteCount: 52, keptCount: 33 },
  labeledCount: 1,
  unreadLabeledCount: 1,
});

const NEW_ENTRY_IDS = Array.from({ length: 120 }, (_, index) => index + 1);

const LONG_TITLE = 'A title far too long for one sidebar row, which has to give way to its columns';

const SAVED_SEARCHES = [
  savedSearchWire({ id: 1, term: LONG_TITLE, includeInDigest: true }),
  savedSearchWire({
    id: 2,
    term: 'typography and every glyph a reader might enjoy',
    wholeWord: true,
    includeInDigest: true,
  }),
];

const FOLLOWED: FollowedStoriesResponseDto = {
  stories: [
    aFollowedStoryWire({
      id: 9,
      headline: LONG_TITLE,
      unreadEntryIds: NEW_ENTRY_IDS,
      newEntryIds: NEW_ENTRY_IDS,
      includeInDigest: true,
    }),
    aFollowedStoryWire({ id: 10, headline: 'A story read to the end', includeInDigest: true }),
  ],
};

/** Every view the groups can show, or none of the optional ones. */
interface Views {
  everyView: boolean;
}

async function stubViews(page: Page, style: SidebarStyle, { everyView }: Views): Promise<void> {
  await stubOneFeedReader(page, 'Fixture feed', everyView ? SAVED_SEARCHES : []);
  const subscriptions = subscriptionsJson(SUBSCRIPTIONS, {
    favoritesCount: 53,
    keptCount: 33,
    sharedCount: 2,
    likedCount: 3,
    viewedCount: 788,
  });
  await page.route(/\/api\/subscriptions(?:[?#]|$)/, (route) =>
    route.fulfill({ json: subscriptions }),
  );
  await stubFeatureCounts(page, {
    forYou: 46,
    yourStream: { available: everyView, unreadCount: 18, entryCount: 18 },
  });
  await page.route(/\/api\/tags(?:[?#]|$)/, (route) => route.fulfill({ json: { tags: [NEWS] } }));
  await page.route(/\/api\/labels(?:[?#]|$)/, (route) => route.fulfill({ json: LABELS }));
  await page.route(
    (url) => url.pathname === '/api/trending/count',
    (route) => route.fulfill({ json: { stories: everyView ? 8 : 0 } }),
  );
  await page.route(
    (url) => url.pathname === '/api/trending/followed',
    (route) => route.fulfill({ json: everyView ? FOLLOWED : { stories: [] } }),
  );
  await stubAccountProfile(
    page,
    {
      sidebarStyle: style,
      trendingEnabled: everyView,
      digest: { ...ACCOUNT_PREFERENCES.digest, enabled: true },
    },
    {
      profile: {
        mail: { enabled: true },
        ai: {
          ready: everyView,
          model: everyView ? 'stub' : null,
          capabilities: null,
          summaries: { available: false, model: null },
        },
      },
    },
  );
  await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.layout': 'magazine' });
}

/** Opens the sidebar (the drawer on a phone) and waits for the given views to stand. */
async function openSidebar(page: Page, style: SidebarStyle, views: Views): Promise<Locator> {
  await stubViews(page, style, views);
  await page.goto('/');
  if (page.viewportSize()!.width < 768) {
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
  }
  const sidebar = page.getByRole('navigation', { name: 'Feeds' });
  await expect(sidebar.getByRole('link', { name: /^All items/ })).toBeVisible();
  const aside = page.locator('aside.sidebar');
  if (style === 'airy') await expect(aside).toHaveClass(/\bsidebar-airy\b/);
  else await expect(aside).not.toHaveClass(/\bsidebar-airy\b/);
  if (views.everyView) {
    await expect(sidebar.getByRole('link', { name: /Trending/ })).toBeVisible();
    await expect(sidebar.getByRole('link', { name: /Your stream/ })).toBeVisible();
    await expect(sidebar.locator('.followed-head')).toBeVisible();
  }
  await page.evaluate(() => document.fonts.ready);
  return sidebar;
}

/** Opens All items, Favorites, Labels, Saved searches and Followed stories through their chevrons. */
async function expandEveryHead(sidebar: Locator): Promise<void> {
  for (const name of [
    'Toggle All items',
    'Show or hide the labels in Favorites',
    'Show or hide your labels',
    'Toggle saved searches',
    'Show or hide followed stories',
  ]) {
    await sidebar.getByRole('button', { name, exact: true }).click();
    await expect(sidebar.getByRole('button', { name, exact: true })).toHaveAttribute(
      'aria-expanded',
      'true',
    );
  }
  await expect(sidebar.locator('.savedsearch-item')).toHaveCount(SAVED_SEARCHES.length);
}

/** A view head with a sublist under it: its host, so the head and the sublist are the host's. */
const HOSTS = {
  'All items': 'app-sidebar-views[section="all-items"]',
  Favorites: 'app-sidebar-collection[collection="favorites"]',
  Labels: 'app-sidebar-collection[collection="labeled"]',
  'Saved searches': 'app-sidebar-saved-searches',
  'Followed stories': 'app-sidebar-followed-stories',
};

const DIGEST_ROWS = '.views-group :is(.savedsearch-item, .followed-row)';

/** The boxes of a marked row's parts, and whether its title is cut off. */
function measureRow(row: Element) {
  const box = (selector: string) => row.querySelector(selector)!.getBoundingClientRect();
  const title = row.querySelector('.name')!;
  const pill = row.querySelector('.whole-word-badge')?.getBoundingClientRect();
  return {
    cutOff: title.scrollWidth > title.clientWidth,
    ellipsis: getComputedStyle(title).textOverflow,
    overflowY: getComputedStyle(title).overflowY,
    pillGap: pill && pill.left - box('.name').right,
    titleRight: (pill ?? box('.name')).right,
    markerLeft: box('app-digest-marker').left,
    markerWidth: box('app-digest-marker').width,
    countLeft: box('.count').left,
    countRight: box('.count').right,
    dotsLeft: box('.dots').left,
  };
}

/** How far each part's vertical middle stands from its row's. */
function measureOffMiddle(row: Element) {
  const middleOf = (element: Element) => {
    const box = element.getBoundingClientRect();
    return box.top + box.height / 2;
  };
  const parts = {
    icon: 'app-icon',
    title: '.name',
    pill: '.whole-word-badge',
    marker: 'app-digest-marker',
    count: '.count',
    dots: '.dots',
  };
  return Object.entries(parts).flatMap(([part, selector]) => {
    const element = row.querySelector(selector);
    return element ? [{ part, off: middleOf(element) - middleOf(row) }] : [];
  });
}

const centresOf = (elements: (SVGElement | HTMLElement)[]) =>
  elements.map((element) => {
    const box = element.getBoundingClientRect();
    return box.left + box.width / 2;
  });

const VIEWPORTS = {
  desktop: { viewport: { width: 1280, height: 1200 } },
  phone: { viewport: { width: 390, height: 1200 }, isMobile: true, hasTouch: true },
};

for (const [device, use] of Object.entries(VIEWPORTS)) {
  for (const style of ['boxed', 'airy'] as const) {
    test.describe(`the ${style} views on a ${device}`, () => {
      test.use(use);

      test('every counter in both groups ends at the same x, a tag row’s', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const rights = await sidebar
          .locator('.views-group :is(.count, .section-count)')
          .evaluateAll((counts) =>
            counts.map((count) => ({
              text: count.closest('.folder-head, .nav, .label-row, .followed-row')!.textContent,
              right: count.getBoundingClientRect().right,
            })),
          );
        expect(rights.length, 'counters to compare').toBeGreaterThanOrEqual(12);
        const tagRow = await sidebar
          .locator('.taghead .count')
          .evaluate((count) => count.getBoundingClientRect().right);
        for (const { text, right } of rights) expectNear(right, tagRow, `${text?.trim()}`);
      });

      test('every ⋯ sits in one column', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        await expect(sidebar.locator(`${DIGEST_ROWS} .dots`)).toHaveCount(4);
        const columnMate = device === 'phone' ? '.savedsearch-head .chevzone' : '.tags-head .dots';
        const [column] = await sidebar.locator(columnMate).evaluateAll(centresOf);
        const menus = await sidebar.locator('.views-group .dots').evaluateAll(centresOf);
        for (const centre of menus) expectNear(centre, column!, 'a ⋯ out of the column');
      });

      test('the open menu of a digest row lies inside the sidebar', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        for (const row of ['.savedsearch-item', '.followed-row']) {
          await sidebar.locator(`${row} .dots`).first().click();
          const menu = sidebar.getByRole('menu');
          await expect(menu).toBeVisible();
          const room = await menu.evaluate((element) => {
            const box = element.getBoundingClientRect();
            const body = element.closest('.sidebar-body')!;
            const { left, top } = body.getBoundingClientRect();
            return {
              left: box.left - left,
              right: left + body.clientWidth - box.right,
              top: box.top - top,
              bottom: top + body.clientHeight - box.bottom,
            };
          });
          for (const [side, distance] of Object.entries(room)) {
            expect(distance, `${row}: room at the ${side}`).toBeGreaterThanOrEqual(0);
          }
          await page.keyboard.press('Escape');
          await expect(menu).toHaveCount(0);
        }
      });

      test('every digest marker sits in one column', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const lefts = await sidebar
          .locator('app-digest-marker')
          .evaluateAll((markers) => markers.map((marker) => marker.getBoundingClientRect().left));
        expect(lefts, 'both saved searches and both stories').toHaveLength(4);
        for (const left of lefts) expectNear(left, lefts[0]!, 'a marker out of the column');
      });

      test('a long title gives way to marker, count and ⋯', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const rows = sidebar
          .locator(DIGEST_ROWS)
          .filter({ hasText: /A title far too long|typography/ });
        await expect(rows).toHaveCount(3);
        for (const row of await rows.all()) {
          const parts = await row.evaluate(measureRow);
          expect(parts.cutOff, 'the title is long enough to be cut off').toBe(true);
          expect(parts.ellipsis).toBe('ellipsis');
          expect(parts.overflowY, 'nothing clips a descender').toBe('visible');
          expect(parts.markerWidth).toBeGreaterThan(0);
          expect(parts.titleRight).toBeLessThanOrEqual(parts.markerLeft);
          expect(parts.markerLeft).toBeLessThanOrEqual(parts.countLeft);
          expect(parts.countRight).toBeLessThanOrEqual(parts.dotsLeft);
          if (parts.pillGap === undefined) continue;
          const gap = await measureToken(row, 'var(--space-1)');
          expectNear(parts.pillGap, gap, 'the pill stays at the word');
        }
      });

      test('every part of a digest row sits on the row’s middle', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const rows = await sidebar.locator(DIGEST_ROWS).all();
        expect(rows).toHaveLength(4);
        const measured = await Promise.all(rows.map((row) => row.evaluate(measureOffMiddle)));
        expect(measured.map((parts) => parts.length)).toEqual([6, 5, 5, 5]);
        for (const { part, off } of measured.flat()) nearWithin(1)(off, 0, part);
      });

      test('a bell’s bubble covers no title, however wide its count (#2982)', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const bubbles = sidebar.locator('app-sidebar-followed-bell .badge');
        await expect(bubbles).toHaveText(['99+', '99+']);
        const gaps = await bubbles.evaluateAll((badges) =>
          badges.map((badge) => {
            const title = badge.closest('a, button')!.querySelector('.name, .label')!;
            return title.getBoundingClientRect().left - badge.getBoundingClientRect().right;
          }),
        );
        for (const gap of gaps) expect(gap).toBeGreaterThanOrEqual(2);
      });

      test('no view row is bold but the current one', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const weights = await sidebar
          .locator('.views-group :is(.label, .name)')
          .evaluateAll((names) =>
            names.map((name) => ({
              text: name.textContent!.trim(),
              current: name.closest('.current, .active') !== null,
              weight: getComputedStyle(name).fontWeight,
            })),
          );
        expect(weights.filter(({ current }) => !current).length).toBeGreaterThanOrEqual(12);
        for (const { text, current, weight } of weights) {
          expect(weight, text).toBe(current ? '600' : '400');
        }
        const allItems = weights.find(({ text }) => text === 'All items');
        expect(allItems?.current, 'All items is the current view').toBe(true);
      });

      test('the groups are two cards with nothing between their views', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const groups = sidebar.locator('.views-group');
        await expect(groups).toHaveCount(2);
        const first = await groups.nth(0).evaluate((group) => {
          const box = group.getBoundingClientRect();
          const rows = [...group.querySelectorAll('.folder-head, .nav, .label-row')];
          return {
            box: { top: box.top, bottom: box.bottom, left: box.left, right: box.right },
            heads: [...group.querySelectorAll('.collection-head')].map((head) => {
              const rect = head.getBoundingClientRect();
              return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right };
            }),
            borders: rows.flatMap((row) => {
              const rowStyle = getComputedStyle(row);
              return ['Top', 'Bottom'].map((side) => ({
                row: row.textContent!.trim(),
                width: parseFloat(rowStyle.getPropertyValue(`border-${side.toLowerCase()}-width`)),
                color: rowStyle.getPropertyValue(`border-${side.toLowerCase()}-color`),
              }));
            }),
            ruleColor: getComputedStyle(group).borderTopColor,
          };
        });
        const secondRule = await groups
          .nth(1)
          .evaluate((group) => getComputedStyle(group).borderTopColor);

        expect(first.heads, 'Favorites, Kept and Labels').toHaveLength(3);
        for (const head of first.heads) {
          expect(head.top).toBeGreaterThanOrEqual(first.box.top);
          expect(head.bottom).toBeLessThanOrEqual(first.box.bottom);
          expect(head.left).toBeGreaterThanOrEqual(first.box.left);
          expect(head.right).toBeLessThanOrEqual(first.box.right);
        }
        for (const { row, width, color } of first.borders) {
          expect(width === 0 || color === 'rgba(0, 0, 0, 0)', `${row} draws a border`).toBe(true);
        }
        if (style === 'airy') {
          expect(secondRule, 'the second group’s rule').not.toBe('rgba(0, 0, 0, 0)');
          expect(first.ruleColor, 'a rule under the search band').toBe('rgba(0, 0, 0, 0)');
        }
      });

      test('an expanded head keeps the row inset', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        await page.mouse.move(page.viewportSize()!.width - 1, page.viewportSize()!.height - 1);
        const [favorites, kept] = await sidebar.locator('.collection-head').evaluateAll((heads) =>
          heads.map((head) => ({
            left: head.getBoundingClientRect().left,
            height: head.getBoundingClientRect().height,
            background: getComputedStyle(head).backgroundColor,
          })),
        );
        expectNear(favorites!.left, kept!.left, 'Favorites against Kept');
        expectNear(favorites!.height, kept!.height, 'Favorites’ height against Kept’s');
        expect(favorites!.background).toBe('rgba(0, 0, 0, 0)');
      });

      test('every view sublist hangs indented on a hairline', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: true });
        await expandEveryHead(sidebar);
        const indent = await measureToken(sidebar, 'var(--space-5)');
        for (const [name, host] of Object.entries(HOSTS)) {
          const hang = await page.locator(host).evaluate((element) => {
            const head = element.querySelector('.folder-head')!;
            const sublist = element.querySelector('.sublist')!;
            const firstRow = sublist.firstElementChild!;
            const rail = getComputedStyle(sublist, '::before');
            return {
              rowLeft: firstRow.getBoundingClientRect().left,
              headLeft: head.getBoundingClientRect().left,
              headIcon: head.querySelector('app-icon')!.getBoundingClientRect().left,
              rowIcon: firstRow.querySelector('app-icon')!.getBoundingClientRect().left,
              railWidth: parseFloat(rail.borderLeftWidth),
              railColor: rail.borderLeftColor,
            };
          });
          expectNear(hang.rowLeft - hang.headLeft, indent, `${name}: the sublist's indent`);
          expect(hang.rowIcon - hang.headIcon, `${name}: icon steps in`).toBeGreaterThan(
            indent / 2,
          );
          expect(hang.railWidth, `${name}: rail`).toBeGreaterThan(0);
          expect(hang.railColor, `${name}: rail colour`).not.toBe('rgba(0, 0, 0, 0)');
        }
      });

      test('an empty second group draws nothing', async ({ page }) => {
        const sidebar = await openSidebar(page, style, { everyView: false });
        const groups = sidebar.locator('.views-group');
        await expect(groups).toHaveCount(2);
        await expect(groups.nth(1)).toBeHidden();
      });
    });
  }
}

test.describe('the airy views in organise mode', () => {
  test.use(VIEWPORTS.phone);

  test('the first group draws its rule under the hint (#3257)', async ({ page }) => {
    const sidebar = await openSidebar(page, 'airy', { everyView: true });
    const firstGroup = sidebar.locator('.views-group').first();
    await expect(firstGroup).toHaveCSS('border-top-color', 'rgba(0, 0, 0, 0)');

    await sidebar.getByRole('switch', { name: 'Organise' }).click();

    await expect(firstGroup).not.toHaveCSS('border-top-color', 'rgba(0, 0, 0, 0)');
  });
});
