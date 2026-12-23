import { expect, Locator, Page } from '@playwright/test';
import { presetLocalStorage } from './support/auth';
import { resolveColour } from './support/colour';
import {
  DESKTOP,
  expectOnCapMiddle,
  measureFirstLine,
  nearWithin,
  PHONE,
  settle,
  Setup,
  Surface,
  test,
} from './support/first-line';
import { anEntryComment, aStory, aStoryArticle } from '../src/testing/entry-testing';
import {
  candidates,
  CAROL,
  DAVE,
  follow,
} from '../src/app/reader/testing/import-candidates.factory';
import { makeTag } from '../src/app/reader/testing/tag.factory';
import { aSubscription } from '../src/testing/subscription-testing';
import { MENU_FINE, openAccountMenu } from './support/menu-rows';
import { contrastOverBrightest, shootWithout } from './support/contrast';
import { boxOf, rightEdge } from './support/geometry';
import {
  ONE_ENTRY,
  openArticle,
  openTagPicker,
  stubArticle,
  stubMagazine,
  stubSuggestedTags,
  stubTaggedMagazine,
  stubTrending,
  TAGS,
} from './support/icon-rows';
import {
  entryWire,
  savedSearchesJson,
  savedSearchWire,
  stubEntryStates,
  subscriptionsJson,
} from './support/reader';
import {
  adminCatalog,
  adminUsers,
  aiSection,
  changeRetention,
  directory,
  filterByFirstTag,
  NAVIGATION,
  openDebugLog,
  openFeedList,
  openProfileLog,
  openRunHistory,
  organise,
  profileLog,
  retention,
  stubJson,
} from './support/settings-pills';
import { HEALTH_DIALOG } from './support/settings-rows';

/** #2877: pills of one size match on screen, whatever they say and whichever component holds them. */
const SETUP: Setup = { theme: 'graphite', step: 100 };
const BADGE_HEIGHT = 18.5;
const MARK_HEIGHT = 12.5;
const COMPACT_HEIGHT = 22.5;
const CHIP_HEIGHT = 29.5;
const CONTROL_HEIGHT = 40;
const TOUCH_CHOSEN_TAG_HEIGHT = 32;
const TAP_TARGET = 44;
const NARROW_PHONE = { width: 320, height: 700 };

const expectSame = nearWithin(0.1);

const HEADER: Surface = { viewport: PHONE, stub: stubTaggedMagazine, path: '/' };

const LONG_NAME = 'A name as long as the server takes, and longer '.repeat(3).slice(0, 100);

const copiesNamed = (sources: string[]) =>
  sources.map((source, index) =>
    entryWire({ id: index + 2, title: 'One', source, subscriptionId: index + 2 }),
  );

/** An entry with every pill but its feed's own, and more copies than its footer names. */
const PILL_ENTRY = entryWire({
  id: 1,
  title: 'One',
  source: 'Heise',
  isKept: true,
  shortPlayerUrl: 'https://www.youtube-nocookie.com/embed/fixture0001#shorts',
  savedSearches: [{ id: 1, slug: '1-harbour', term: 'harbour' }],
  labels: ['Weekend', 'Research', 'Travel', 'Recipes'].map((name, index) => ({
    id: index + 1,
    name,
    color: null,
    icon: null,
  })),
  duplicates: copiesNamed(['Golem', 'taz', 'Zeit', 'Spiegel', 'Ars Technica']),
});

const PILLS: Surface = {
  viewport: PHONE,
  stub: (page) => stubMagazine(page, [PILL_ENTRY], { tags: TAGS }),
  path: '/?view=all',
};

const sharesBy = (names: string[]) =>
  names.map((name, index) => ({
    ...entryWire({ id: 700 + index, title: 'Shared article', source: name, subscriptionId: 1 }),
    poster: { name, url: `https://social.invalid/${index}`, imageUrl: null },
  }));

const sharedStory = (names: string[]): Surface => ({
  viewport: PHONE,
  storage: { 'sfr.layout': 'magazine' },
  stub: async (page) => {
    const shares = sharesBy(names);
    const story = aStory({
      id: 601,
      outletCount: 2,
      articles: [
        aStoryArticle({ id: 601, source: 'Outlet 601', shares }),
        aStoryArticle({ id: 602, source: 'Outlet 602', shares }),
      ],
    });
    await stubTrending(page);
    await stubEntryStates(page, [...story.articles, ...shares]);
    await page.route(
      (url) => url.pathname === '/api/trending',
      (route) =>
        route.fulfill({
          json: { window: 'day', builtAt: '2026-11-24T08:00:00Z', stories: [story] },
        }),
    );
  },
  path: '/?view=trending&window=day',
});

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

async function expectHeightOfAll(pills: Locator, height: number, label: string): Promise<void> {
  await expect(pills.first(), label).toBeVisible();
  for (const pill of await pills.all()) {
    expectSame((await boxOf(pill)).height, height, `${label} "${await pill.innerText()}"`);
  }
}

test('entry pills, Also in and sharers share one height', async ({ openSurface }) => {
  const list = await openSurface(SETUP, PILLS);
  await expect(list.locator('app-entry-pills > button')).toBeVisible();
  await settle(list, SETUP.theme);
  await expectHeightOfAll(list.locator('app-entry-pills > *'), COMPACT_HEIGHT, 'entry pill');
  await expectHeightOfAll(list.locator('.also-foot > button'), COMPACT_HEIGHT, 'Also in');

  const trending = await openSurface(SETUP, sharedStory(['Ann', 'Bo', 'Cy', 'Dee']));
  await expect(trending.locator('.sharers-more')).toBeVisible();
  await settle(trending, SETUP.theme);
  await expectHeightOfAll(trending.locator('.sharers > button'), COMPACT_HEIGHT, 'sharer');
  await expectHeightOfAll(
    trending.locator('app-story-sources .toggle'),
    COMPACT_HEIGHT,
    'story sources',
  );
});

/** The page `offset` right of the pill's left end, at its middle: inside it when positive, its ground when negative. */
async function shootBeside(pill: Locator, offset: number): Promise<string> {
  const { x, y, height } = await boxOf(pill);
  const point = { x: Math.round(x) + offset, y: Math.round(y + height / 2) };
  return shootWithout(pill.page(), '.pill-label', { ...point, width: 1, height: 1 });
}

for (const { name, layout, magazineStyle, within } of [
  { name: 'a list row', layout: 'pane', magazineStyle: 'boxed', within: 'app-entry-row' },
  { name: 'an airy block', layout: 'magazine', magazineStyle: 'airy', within: '.magazine.airy' },
  {
    name: 'a boxed card',
    layout: 'magazine',
    magazineStyle: 'boxed',
    within: '.magazine:not(.airy)',
  },
] as const) {
  test(`a hovered pill still shows on ${name}`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, {
      ...PILLS,
      storage: { 'sfr.layout': layout },
      profile: { preferences: { magazineStyle } },
    });
    const block = page.locator(within);
    const pills = [block.locator('.also-entry').first(), block.locator('.also-more')];
    await expect(pills[1]).toBeVisible();
    await settle(page, SETUP.theme);

    for (const pill of pills) {
      await pill.scrollIntoViewIfNeeded();
      const resting = await shootBeside(pill, 4);
      await pill.hover();
      const hovered = await shootBeside(pill, 4);
      const label = await pill.innerText();
      expect.soft(hovered, `"${label}" against its ground`).not.toBe(await shootBeside(pill, -2));
      expect.soft(hovered, `"${label}" against itself at rest`).not.toBe(resting);
      expect.soft(await contrastOverBrightest(pill, hovered), label).toBeGreaterThanOrEqual(4.5);
    }
  });
}

const SEARCHES: Surface = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await page.route(
      (url) => url.pathname === '/api/saved-searches',
      (route) =>
        route.fulfill({
          json: savedSearchesJson(
            savedSearchWire({ id: 1, term: 'harbour', wholeWord: true, slug: '1-harbour' }),
            savedSearchWire({ id: 2, term: 'tidal barrier', phrase: true, slug: '2-barrier' }),
          ),
        }),
    );
  },
  path: '/?view=all',
};

const VIDEO_TRACK = {
  url: 'https://www.youtube.com/watch?v=fixture0001',
  title: 'A video',
  entry: {
    id: 1,
    title: 'A video',
    excerpt: 'An excerpt.',
    feedTitle: 'Fixture feed',
    publishedAt: '2026-11-01T00:00:00+00:00',
  },
  faviconUrl: null,
  imageUrl: null,
  durationInSeconds: 600,
  chapters: [
    { startSeconds: 0, title: 'Opening' },
    { startSeconds: 30, title: 'Main' },
  ],
};

const player = (viewport: Surface['viewport']): Surface => ({
  viewport,
  storage: {
    'sfr.audio': JSON.stringify({ tracks: [VIDEO_TRACK], index: 0, position: 0 }),
  },
  stub: async (page) => {
    await page.route(
      (url) => url.hostname !== 'localhost',
      (route) => route.abort(),
    );
    await stubMagazine(page, ONE_ENTRY);
  },
  path: '/?subscription=1',
});

async function openPlayer(page: Page): Promise<void> {
  await page.getByRole('button', { name: 'Open player', exact: true }).click();
  await expect(page.getByRole('dialog').locator('.art-box')).toBeVisible();
}

interface BadgeCase {
  name: string;
  surface: Surface;
  open?: (page: Page) => Promise<void>;
  badge: string;
  height?: number;
  /** What must not grow: the badge's line, or the bar it sits in. */
  line: string;
}

const searchFor = (term: string, viewport: Surface['viewport']): Surface => ({
  viewport,
  stub: (page) => stubMagazine(page, ONE_ENTRY),
  path: `/?q=${encodeURIComponent(term)}`,
});

const BADGE_CASES: BadgeCase[] = [
  {
    name: 'the OP marker',
    surface: {
      viewport: DESKTOP,
      stub: async (page) => {
        await stubArticle(page);
        const comments = ['The Author', 'Someone Else', 'Third Person'].map((author, index) =>
          anEntryComment({ author, byEntryAuthor: index === 0 }),
        );
        await page.route(
          (url) => url.pathname === '/api/entries/1/comments',
          (route) =>
            route.fulfill({
              json: { status: 'ok', fetchedAt: '2026-11-24T11:00:00Z', omitted: 0, comments },
            }),
        );
      },
      path: '/?subscription=1',
    },
    open: openArticle,
    badge: 'app-entry-comments .op',
    line: 'app-entry-comments li.comment .byline',
  },
  {
    name: 'the recommendation score',
    surface: {
      viewport: DESKTOP,
      stub: async (page) => {
        const recommended = {
          ...ONE_ENTRY[0],
          recommendationScore: 873,
          recommendationReason: 'You read a lot about harbours.',
        };
        await stubMagazine(page, [recommended]);
        await page.route('**/api/recommendations/runs/current', (route) =>
          route.fulfill({
            json: {
              status: 'completed',
              batchesTotal: 1,
              batchesDone: 1,
              error: null,
              background: true,
              forYou: { totalCount: 1, generatedAt: '2026-11-24T10:00:00Z', newestRunId: 1 },
            },
          }),
        );
      },
      path: '/?view=for-you',
    },
    badge: 'app-recommendation-strip .score',
    line: 'app-recommendation-strip .reason',
  },
  {
    name: "a list's count",
    surface: {
      viewport: PHONE,
      stub: (page) => stubMagazine(page, ONE_ENTRY, { unreadCount: 12, entryCount: 30 }),
      path: '/?subscription=1',
    },
    badge: 'app-list-header .title-count',
    line: 'app-list-header .title-row',
  },
  ...[PHONE, DESKTOP].flatMap((viewport) => [
    {
      name: `a search's count at ${viewport.width}px`,
      surface: searchFor('harbour', viewport),
      badge: 'app-list-header .results-count',
      line: 'app-list-header .title-row',
    },
    {
      name: `the whole-word marker at ${viewport.width}px`,
      surface: searchFor('harbour ', viewport),
      badge: 'app-list-header .whole-word-badge:visible',
      line: 'app-list-header .title-row',
    },
    {
      name: `the phrase marker at ${viewport.width}px`,
      surface: searchFor('"tidal barrier"', viewport),
      badge: 'app-list-header .phrase-badge:visible',
      line: 'app-list-header .title-row',
    },
  ]),
  {
    name: "the account menu's unseen count",
    surface: MENU_FINE,
    open: async (page) => {
      await openAccountMenu(page);
    },
    badge: '.account .menu .unseen-count',
    line: '.account .menu a.item',
  },
  ...['whole-word', 'phrase'].map((mode) => ({
    name: `the sidebar's ${mode} marker`,
    surface: SEARCHES,
    open: async (page: Page) => {
      await page.locator('app-sidebar-saved-searches .chevzone').click();
    },
    badge: `app-sidebar-saved-searches .${mode}-badge`,
    height: MARK_HEIGHT,
    line: `.savedsearch-item:has(.${mode}-badge)`,
  })),
  {
    name: 'the chapter count',
    surface: player(PHONE),
    open: openPlayer,
    badge: '[role=dialog] .chapters-heading .count',
    line: '[role=dialog] .chapters-heading',
  },
  {
    name: 'a settings navigation count',
    surface: NAVIGATION,
    badge: 'app-settings-nav:visible a[href="/settings/organise"] .badge',
    line: 'app-settings-nav:visible a[href="/settings/organise"]',
  },
  {
    name: 'a closed settings group',
    surface: NAVIGATION,
    badge: 'app-settings-nav:visible .group-head .badge',
    line: 'app-settings-nav:visible .group-head:has(.badge)',
  },
  {
    name: 'the failed-mail count',
    surface: { ...NAVIGATION, path: '/settings/admin/mail' },
    badge: 'app-mail-section .health-head > span:last-child',
    line: 'app-mail-section .health-head',
  },
  {
    name: 'the feed health',
    surface: HEALTH_DIALOG,
    open: HEALTH_DIALOG.open,
    badge: 'app-health-error-dialog span[headerActions]',
    line: 'app-health-error-dialog .head',
  },
  {
    name: 'the model in use',
    surface: aiSection(DESKTOP),
    badge: 'app-ai-model-row .is-in-use .side > .badge:last-child',
    line: 'app-ai-model-row .is-in-use',
  },
  {
    name: 'the run status of the debug log',
    surface: aiSection(DESKTOP),
    open: openDebugLog,
    badge: '.debug-panel__status',
    line: '.debug-panel__summary',
  },
  {
    name: 'the run history',
    surface: aiSection(DESKTOP),
    open: openRunHistory,
    badge: '.run-history-month__status-word',
    line: '.run-history-month__list .run-history-month__row',
  },
  {
    name: 'the directory scope',
    surface: directory(DESKTOP),
    badge: 'app-feed-directory-section .scope-chip',
    line: 'app-feed-directory-section .scope-line',
  },
  ...[PHONE, DESKTOP].map((viewport) => ({
    name: `Following at ${viewport.width}px`,
    surface: directory(viewport),
    badge: 'app-feed-directory-row .follow',
    line: 'app-feed-directory-row .host',
  })),
  {
    name: 'the tag-filter count',
    surface: organise(DESKTOP),
    open: async (page) => {
      await openFeedList(page);
      await filterByFirstTag(page);
    },
    badge: '[data-test=tag-filter] > span',
    line: '[data-test=tag-filter]',
  },
  {
    name: "a user's status",
    surface: adminUsers(DESKTOP),
    badge: 'app-admin-users li.row .badge',
    line: 'app-admin-users li.row:has(.badge) .line',
  },
  ...['.category > .row', '.feed .title'].map((line) => ({
    name: `Inactive in the catalog's ${line}`,
    surface: adminCatalog(DESKTOP),
    badge: `app-admin-catalog ${line} .badge`,
    line: `app-admin-catalog ${line}`,
  })),
];

for (const { name, surface, open, badge, height = BADGE_HEIGHT, line } of BADGE_CASES) {
  test(`a badge does not make its line taller: ${name}`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, surface);
    await open?.(page);
    const pill = page.locator(badge).first();
    await expect(pill).toBeVisible();
    await settle(page, SETUP.theme);
    expectSame((await boxOf(pill)).height, height, 'badge height');

    const row = page.locator(line).first();
    const withBadge = (await boxOf(row)).height;
    await pill.evaluate((element) => element.style.setProperty('display', 'none', 'important'));
    expectSame(withBadge, (await boxOf(row)).height, 'line height');
  });
}

const LONG_LABEL_CASES: { name: string; surface: Surface; pill: string; within: string }[] = [
  {
    name: 'tag',
    surface: {
      ...PILLS,
      stub: (page) => stubMagazine(page, ONE_ENTRY, { tags: [makeTag(9, LONG_NAME)] }),
    },
    pill: 'app-entry-pills a.pill',
    within: 'app-entry-row',
  },
  {
    name: 'Also in',
    surface: {
      ...PILLS,
      stub: (page) => stubMagazine(page, [{ ...PILL_ENTRY, duplicates: copiesNamed([LONG_NAME]) }]),
    },
    pill: '.also-entry',
    within: 'app-entry-row',
  },
  {
    name: 'sharer',
    surface: sharedStory([LONG_NAME]),
    pill: '.sharer',
    within: '.row-slot-inner',
  },
];

for (const { name, surface, pill: selector, within } of LONG_LABEL_CASES) {
  test(`a long ${name} name ellipsises inside a 320px phone`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, { ...surface, viewport: NARROW_PHONE });
    const pill = page.locator(selector).first();
    await expect(pill).toBeVisible();
    await settle(page, SETUP.theme);

    expect(await rightEdge(pill)).toBeLessThanOrEqual(
      await rightEdge(page.locator(within).first()),
    );
    expectSame((await boxOf(pill)).height, COMPACT_HEIGHT, 'pill height');
    const label = pill.locator('.pill-label');
    await expect(label).toHaveCSS('text-overflow', 'ellipsis');
    await expect(label).toHaveCSS('overflow-y', 'visible');
    const { content, box } = await label.evaluate((element) => ({
      content: element.scrollWidth,
      box: element.clientWidth,
    }));
    expect(content, 'the name is cut').toBeGreaterThan(box);
  });
}

test('list pills follow the text size, header chips do not', async ({ openSurface }) => {
  const page = await openSurface({ ...SETUP, step: 150 }, PILLS);
  const pill = page.locator('app-entry-pills a.pill').first();
  await expect(pill).toBeVisible();
  await settle(page, SETUP.theme);

  expectSame((await boxOf(pill)).height, 30.75, 'entry pill height');
  expectSame((await boxOf(tagChip(page))).height, CHIP_HEIGHT, 'tag chip height');
});

test('a sharer keeps its enlarged touch area', async ({ openSurface }) => {
  const page = await openSurface(SETUP, { ...sharedStory(['Ann']), touch: true });
  const sharer = page.locator('.sharer').first();
  await expect(sharer).toBeVisible();
  await settle(page, SETUP.theme);
  await sharer.scrollIntoViewIfNeeded();

  const hitsPill = await sharer.evaluate((element) => {
    const { left, top, width } = element.getBoundingClientRect();
    return document.elementFromPoint(left + width / 2, top - 4) === element;
  });
  expect(hitsPill, '4px above the pill').toBe(true);
});

test('Update available is a compact pill', async ({ openSurface }) => {
  const page = await openSurface(SETUP, {
    viewport: DESKTOP,
    stub: async (page) => {
      await stubMagazine(page, ONE_ENTRY);
      await page.route('**/api/version**', (route) =>
        route.fulfill({
          json: {
            version: 'v1.0.0',
            commit: 'abc',
            builtAt: '2026-11-01T00:00:00Z',
            updateAvailable: true,
            latest: { version: 'v9.9.9', notesUrl: 'https://releases.invalid/' },
          },
        }),
      );
    },
    path: '/?view=all',
  });
  const update = page.locator('app-sidebar-foot .update-badge');
  await expect(update).toBeVisible();
  await settle(page, SETUP.theme);

  expectSame((await boxOf(update)).height, COMPACT_HEIGHT, 'update pill height');
  await expect(update).toHaveCSS('color', await resolveColour(update, 'var(--accent)'));
});

/** How far off the pill's middle its icon sits, sideways and up or down. */
async function iconOffCentre(pill: Locator): Promise<{ sideways: number; upright: number }> {
  const [box, icon] = await Promise.all([boxOf(pill), boxOf(pill.locator('app-icon'))]);
  return {
    sideways: icon.x + icon.width / 2 - (box.x + box.width / 2),
    upright: icon.y + icon.height / 2 - (box.y + box.height / 2),
  };
}

for (const { name, viewport, labelled } of [
  { name: 'with its label', viewport: DESKTOP, labelled: true },
  { name: 'without its label', viewport: NARROW_PHONE, labelled: false },
]) {
  test(`the video buttons are chips, Wider ${name}`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, player(viewport));
    await openPlayer(page);
    const dialog = page.getByRole('dialog');
    const show = dialog.locator('.show-video');
    await expect(show).toBeVisible();
    await settle(page, SETUP.theme);
    expectSame((await boxOf(show)).height, CHIP_HEIGHT, 'Show video height');
    await expect(show).toHaveCSS(
      'background-color',
      await resolveColour(show, 'var(--media-scrim)'),
    );
    await expect(show).toHaveCSS('color', await resolveColour(show, 'var(--on-media-scrim)'));
    await show.hover();
    await expect(show).toHaveCSS(
      'background-color',
      await resolveColour(show, 'var(--media-scrim)'),
    );
    await expect(show).toHaveCSS('color', await resolveColour(show, 'var(--on-media-scrim)'));

    await show.click();
    const wider = dialog.locator('.cinema-toggle');
    await expect(wider).toBeVisible();
    await settle(page, SETUP.theme);
    await expect(wider.locator('.cinema-label')).toBeVisible({ visible: labelled });
    expectSame((await boxOf(dialog.locator('.hide-video'))).height, CHIP_HEIGHT, 'Hide video');
    expectSame((await boxOf(wider)).height, CHIP_HEIGHT, 'Wider height');
    if (!labelled) {
      const off = await iconOffCentre(wider);
      expect(Math.abs(off.sideways), 'icon off centre sideways').toBeLessThanOrEqual(0.1);
      expect(Math.abs(off.upright), 'icon off centre upright').toBeLessThanOrEqual(0.5);
    }
  });
}

const discover = (viewport: Surface['viewport']): Surface => ({
  viewport,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubJson(page, '/api/catalog', {
      categories: ['Technology', 'Science', 'Politics'].map((name, index) => ({
        id: index + 1,
        key: name.toLowerCase(),
        name,
        icon: 'memory',
        color: '#3b82f6',
        feeds: [1, 2].map((feed) => ({
          id: (index + 1) * 100 + feed,
          title: `${name} feed ${feed}`,
          description: 'A stubbed catalog feed',
          siteUrl: null,
          subscribed: false,
        })),
      })),
    });
  },
  path: '/discover',
});

test('a selected category chip has the shared pressed look', async ({ openSurface }) => {
  const page = await openSurface(SETUP, discover(PHONE));
  const chip = page.locator('app-category-chips button[aria-current=true]');
  await expect(chip).toBeVisible();
  await settle(page, SETUP.theme);

  await expect(chip).toHaveCSS('color', await resolveColour(chip, 'var(--accent)'));
  await expect(chip).toHaveCSS('font-weight', '400');
  const fill = await resolveColour(chip, 'var(--accent-soft)');
  const background = await chip.evaluate((element) => getComputedStyle(element).backgroundImage);
  expect(background, 'fill').toContain(`linear-gradient(${fill}`);
});

test('category chips are as tall as a form control', async ({ openSurface }) => {
  const page = await openSurface(SETUP, discover(PHONE));
  await page.locator('app-discover button.card').first().click();
  const chips = page.locator('app-category-chips button');
  await expect(chips.first().locator('.count')).toHaveText('1');
  await settle(page, SETUP.theme);

  await expectHeightOfAll(chips, CONTROL_HEIGHT, 'category chip');
});

test('Select all and Clear are chips whose hover shows', async ({ openSurface }) => {
  const page = await openSurface(SETUP, discover(DESKTOP));
  const actions = page.locator('app-discover .cat-act').first().locator('button');
  await expect(actions.first()).toBeVisible();
  await settle(page, SETUP.theme);
  await expectHeightOfAll(actions, CHIP_HEIGHT, 'action');

  const ground = await page
    .locator('app-discover .cat-head')
    .first()
    .evaluate((element) => getComputedStyle(element).backgroundColor);
  for (const action of await actions.all()) {
    await expect(action).toHaveCSS(
      'background-color',
      await resolveColour(action, 'var(--accent-soft)'),
    );
    await action.hover();
    await expect(action).toHaveCSS(
      'background-color',
      await resolveColour(action, 'var(--surface-0)'),
    );
    await expect(action).not.toHaveCSS('background-color', ground);
  }
});

const NETWORK_ACCOUNTS = ['bluesky', 'mastodon', 'lemmy'].map((network, index) => ({
  id: index + 11,
  network,
  handle: `ada@${network}.invalid`,
  status: 'connected',
  serviceUrl: `https://${network}.invalid`,
}));

/** Posting to Bluesky succeeds, posting to Mastodon fails. */
const COMPOSER: Surface = {
  viewport: DESKTOP,
  stub: async (page) => {
    await stubArticle(page, { post: ONE_ENTRY[0] });
    await stubJson(page, '/api/subscriptions', {
      ...subscriptionsJson([
        aSubscription({ title: 'Fixture feed', unreadCount: 1, entryCount: 1 }),
      ]),
      socialAccounts: NETWORK_ACCOUNTS,
    });
    await page.route('**/api/social/link-composer', (route) => {
      const { network } = route.request().postDataJSON() as { network: string };
      const account = NETWORK_ACCOUNTS.find((each) => each.network === network)!;
      return route.fulfill({
        json: {
          kind: 'link',
          accounts: [{ id: account.id, handle: account.handle }],
          accountId: account.id,
          canSend: true,
          maxCharacters: 300,
          visibility: network === 'mastodon' ? 'public' : null,
          text: '',
          subject: {
            kind: 'link',
            card: {
              url: 'https://fixtures.invalid/1',
              title: 'One',
              description: null,
              imageUrl: null,
              siteName: 'fixtures.invalid',
            },
          },
          lemmy: null,
          media: null,
        },
      });
    });
    await page.route(
      (url) => url.pathname === '/api/social/links',
      (route) =>
        route.request().postDataJSON().network === 'mastodon'
          ? route.fulfill({ status: 503, json: { title: 'Mastodon is unavailable' } })
          : route.fulfill({
              status: 201,
              json: { address: 'post', url: 'https://bluesky.invalid/post/1' },
            }),
    );
  },
  path: '/?subscription=1',
};

async function openComposerForTwo(page: Page): Promise<Locator> {
  await page.locator('app-entry-list').getByText(ONE_ENTRY[0].title, { exact: true }).click();
  await page.getByRole('button', { name: 'Share', exact: true }).first().click();
  await page.getByRole('menuitem', { name: 'Post on Bluesky' }).click();
  const networks = page.locator('app-network-pills button');
  await networks.filter({ hasText: 'Mastodon' }).click();
  await expect(networks.filter({ hasText: 'Mastodon' })).toHaveAttribute('aria-pressed', 'true');
  return networks;
}

test('composer networks are chips, on, off, sent or failed', async ({ openSurface }) => {
  const page = await openSurface(SETUP, COMPOSER);
  const networks = await openComposerForTwo(page);
  await settle(page, SETUP.theme);
  await expect(networks).toHaveCount(3);
  await expectHeightOfAll(networks, CHIP_HEIGHT, 'network');

  await page.getByRole('button', { name: 'Post to both' }).click();
  await expect(networks.filter({ hasText: 'Posted' })).toBeVisible();
  await settle(page, SETUP.theme);
  await expectHeightOfAll(networks, CHIP_HEIGHT, 'network after sending');
  await expect(networks.filter({ hasText: 'Posted' })).toHaveCSS('opacity', '1');
});

test('a failed, selected network is red', async ({ openSurface }) => {
  const page = await openSurface(SETUP, COMPOSER);
  const networks = await openComposerForTwo(page);
  await page.getByRole('button', { name: 'Post to both' }).click();
  await expect(page.getByRole('button', { name: 'Retry Mastodon' })).toBeVisible();
  await settle(page, SETUP.theme);

  const failed = networks.filter({ hasText: 'Mastodon' });
  await expect(failed).toHaveAttribute('aria-pressed', 'true');
  await expect(failed).toHaveCSS('color', await resolveColour(failed, 'var(--danger)'));
  await expect(failed).toHaveCSS(
    'background-color',
    await resolveColour(failed, 'var(--bg-danger)'),
  );
});

const importDialog = (viewport: Surface['viewport'], touch: boolean): Surface => ({
  viewport,
  touch,
  stub: async (page) => {
    await stubMagazine(page, ONE_ENTRY);
    await stubJson(page, '/api/me/social-accounts', {
      accounts: [
        {
          id: 1,
          network: 'bluesky',
          serviceUrl: 'https://bsky.invalid',
          handle: 'ada.bsky.invalid',
          status: 'connected',
          isDefault: false,
          credentialHint: '1234',
          connectedAt: '2026-10-01T00:00:00+00:00',
          sync: { checkedAt: null, skipped: null, changes: [] },
        },
      ],
    });
    await stubJson(
      page,
      '/api/me/social-accounts/1/import-candidates',
      candidates({ follows: [follow(), CAROL, DAVE] }),
    );
  },
  path: '/settings/social',
});

async function openImport(page: Page): Promise<void> {
  await page.locator('[data-testid=social-import-1] button').click();
  await expect(page.locator('[data-testid=social-import-follows]')).toBeVisible();
}

test('import filters keep the tap target on touch', async ({ openSurface }) => {
  const page = await openSurface(SETUP, importDialog(PHONE, true));
  await openImport(page);
  await settle(page, SETUP.theme);

  const filters = page.locator('[data-testid^=social-import-state-]');
  await expectHeightOfAll(filters, TAP_TARGET, 'import filter');
  await expect(filters.first()).toHaveCSS(
    'color',
    await resolveColour(filters.first(), 'var(--accent)'),
  );
});

test('import filters are chips and the row states badges', async ({ openSurface }) => {
  const page = await openSurface(SETUP, importDialog(DESKTOP, false));
  await openImport(page);
  await settle(page, SETUP.theme);

  await expectHeightOfAll(
    page.locator('[data-testid^=social-import-state-]'),
    CHIP_HEIGHT,
    'import filter',
  );
  const rows = page.locator('[data-testid=social-import-follows] .row');
  for (const state of ['New', 'No longer followed']) {
    const badge = rows.getByText(state, { exact: true });
    expectSame((await boxOf(badge)).height, BADGE_HEIGHT, state);
  }

  const pressed = page.locator('[data-testid^=social-import-state-][aria-pressed=true]');
  const accent = await resolveColour(pressed, 'var(--accent)');
  await expect(pressed.locator('.count')).toHaveCSS('color', accent);

  const chosen = rows.filter({ hasText: 'New' }).first();
  await chosen.click();
  await expect(chosen).toHaveClass(/is-chosen/);
  const ground = await chosen.evaluate((element) => getComputedStyle(element).backgroundColor);
  const badge = chosen.getByText('New', { exact: true });
  await expect(badge).not.toHaveCSS('background-color', ground);
});

test('feed preview facts are badges', async ({ openSurface }) => {
  const facts = { title: 'Alpha', itemCount: 1, content: 'summary', hasImages: true, items: [] };
  const page = await openSurface(SETUP, {
    viewport: DESKTOP,
    stub: async (page) => {
      await stubMagazine(page, ONE_ENTRY);
      await stubJson(page, '/api/feeds/discover', {
        candidates: [
          { url: 'https://a.invalid/rss', title: 'A', format: 'rss', label: 'RSS', preview: facts },
          {
            url: 'https://a.invalid/',
            title: 'B',
            format: 'scraped',
            label: 'Web page',
            preview: facts,
          },
        ],
      });
    },
    path: '/settings/organise',
  });
  await page.locator('[data-test=add-feed] button').click();
  const url = page.locator('app-add-feed-dialog input[type=url]');
  await expect(url).toBeFocused();
  await url.fill('https://a.invalid/');
  await page.locator('app-add-feed-dialog button[type=submit]').click();
  const badges = page.locator('app-add-feed-dialog .badge');
  await expect(badges).toHaveCount(7);
  await settle(page, SETUP.theme);

  await expectHeightOfAll(badges, BADGE_HEIGHT, 'fact');
});

for (const { pointer, viewport, touch, height } of [
  { pointer: 'a mouse', viewport: DESKTOP, touch: false, height: CHIP_HEIGHT },
  { pointer: 'touch', viewport: PHONE, touch: true, height: TOUCH_CHOSEN_TAG_HEIGHT },
]) {
  test(`chosen tags keep their height and remove button with ${pointer}`, async ({
    openSurface,
  }) => {
    const page = await openSurface(SETUP, {
      viewport,
      touch,
      stub: stubTaggedMagazine,
      path: '/?subscription=1',
    });
    await openTagPicker(page);
    const chips = page.locator('app-tag-chips .chip');
    await expect(chips).toHaveCount(2);
    await settle(page, SETUP.theme);
    await expectHeightOfAll(chips, height, 'chosen tag');

    const remove = chips.first().locator('.remove');
    const [box, chip] = await Promise.all([boxOf(remove), boxOf(chips.first())]);
    const side = touch ? 24 : 20;
    expectSame(box.width, side, 'remove width');
    expectSame(box.height, side, 'remove height');
    expectSame(box.y + box.height / 2, chip.y + chip.height / 2, 'remove centre');
    const hits = await remove.evaluate((element) => {
      const { left, top, bottom, width } = element.getBoundingClientRect();
      return [top + 1, bottom - 1].map((y) =>
        element.contains(document.elementFromPoint(left + width / 2, y)),
      );
    });
    expect(hits, 'the remove button takes a press at its top and bottom').toEqual([true, true]);
  });

  test(`suggested tags are dashed with ${pointer}`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, {
      viewport,
      touch,
      stub: stubSuggestedTags,
      path: '/?subscription=1',
    });
    await openTagPicker(page);
    const suggestions = page.locator('app-tag-picker .suggestion');
    await expect(suggestions).toHaveCount(2);
    await settle(page, SETUP.theme);
    await expectHeightOfAll(suggestions, touch ? TAP_TARGET : CHIP_HEIGHT, 'suggested tag');

    const first = suggestions.first();
    await expect(first).toHaveCSS('border-style', 'dashed');
    await expect(first).toHaveCSS('font-size', '13px');
    await expect(first).toHaveCSS(
      'border-color',
      await resolveColour(first, 'var(--border-strong)'),
    );
    const ring = await first.evaluate((element) => getComputedStyle(element, '::after').content);
    expect(ring, 'no ring over the dashes').toBe('none');
  });
}

for (const { name, stub, pill: selector } of [
  {
    name: 'chosen',
    stub: (page: Page) => stubMagazine(page, ONE_ENTRY, { tags: [makeTag(9, LONG_NAME)] }),
    pill: 'app-tag-chips .chip',
  },
  {
    name: 'suggested',
    stub: async (page: Page) => {
      const tags = [makeTag(9, LONG_NAME)];
      await stubSuggestedTags(page);
      await stubJson(page, '/api/tags', { tags });
      await stubJson(
        page,
        '/api/subscriptions',
        subscriptionsJson([
          aSubscription({ title: 'Fixture feed', unreadCount: 1, entryCount: 1 }),
          aSubscription({ id: 2, title: 'Donor', tags, unreadCount: 1, entryCount: 1 }),
        ]),
      );
    },
    pill: 'app-tag-picker .suggestion',
  },
]) {
  test(`a long ${name} tag name ends inside its chip in the tag picker`, async ({
    openSurface,
  }) => {
    const page = await openSurface(SETUP, { viewport: DESKTOP, stub, path: '/?subscription=1' });
    await openTagPicker(page);
    const pill = page.locator(selector).first();
    await expect(pill).toBeVisible();
    await settle(page, SETUP.theme);

    const [box, text] = await Promise.all([boxOf(pill), visibleTextSpan(pill)]);
    expectSame(box.height, CHIP_HEIGHT, 'chip height');
    expect(text.left, 'text starts inside the chip').toBeGreaterThanOrEqual(box.x);
    expect(text.right, 'text ends inside the chip').toBeLessThanOrEqual(box.x + box.width);
    expect(await rightEdge(pill), 'chip ends inside the picker').toBeLessThanOrEqual(
      await rightEdge(page.locator('app-tag-picker')),
    );
    await expect(pill.locator('.label')).toHaveCSS('text-overflow', 'ellipsis');
    if (name === 'chosen') {
      const remove = await boxOf(pill.locator('.remove'));
      expect(text.right, 'text ends before the remove button').toBeLessThanOrEqual(remove.x);
      expect(remove.x + remove.width).toBeLessThanOrEqual(box.x + box.width);
    }
  });
}

async function expectTextInside(pill: Locator): Promise<void> {
  const box = await boxOf(pill);
  const text = await visibleTextSpan(pill);
  expect(text.left, 'text starts inside the pill').toBeGreaterThanOrEqual(box.x);
  expect(text.right, 'text ends inside the pill').toBeLessThanOrEqual(box.x + box.width);
}

for (const { language, theme } of [
  { language: 'en', theme: 'graphite' },
  { language: 'en', theme: 'classic' },
  { language: 'de', theme: 'graphite' },
  { language: 'fr', theme: 'graphite' },
  { language: 'es', theme: 'graphite' },
] as const) {
  for (const viewport of [DESKTOP, PHONE]) {
    test(`every debug verdict fits on one line at ${viewport.width}px in ${language}, ${theme}`, async ({
      openSurface,
    }) => {
      const page = await openSurface(
        { theme, step: 100 },
        {
          ...aiSection(viewport),
          storage: { 'sfr.lang': language },
          profile: { locale: language },
        },
      );
      await openDebugLog(page);
      await expect(page.locator('html')).toHaveAttribute('lang', language);
      await settle(page, theme);

      const verdicts = page.locator('.debug-entry__verdict');
      await expect(verdicts).toHaveCount(3);
      await expectHeightOfAll(verdicts, BADGE_HEIGHT, 'verdict');
      const failed = page.locator('.debug-entry__row', { hasText: 'transport-failed' });
      const pill = await boxOf(failed.locator('.debug-entry__verdict'));
      await expectTextInside(failed.locator('.debug-entry__verdict'));
      expect(pill.x + pill.width, 'pill ends inside the row').toBeLessThanOrEqual(
        await rightEdge(failed),
      );
      if (viewport === PHONE) {
        const time = await boxOf(failed.locator('.debug-entry__time'));
        expect(pill.y, 'pill stays on the first line').toBeLessThan(time.y + time.height);
        const row = await boxOf(failed);
        expect(row.height, 'a phone row has two lines').toBeLessThan(3 * time.height);
      }
      if (viewport === DESKTOP) {
        const sizes = await boxOf(failed.locator('.debug-entry__sizes'));
        expect(pill.x + pill.width, 'pill ends before the sizes').toBeLessThanOrEqual(sizes.x);
      }
    });
  }
}

test('the profile log at 600px keeps its verdict and its call name whole', async ({
  openSurface,
}) => {
  const page = await openSurface(SETUP, profileLog({ width: 600, height: 800 }));
  await openProfileLog(page);
  await settle(page, SETUP.theme);

  const row = page.locator('.debug-entry__row', { hasText: 'transport-failed' });
  const verdict = row.locator('.debug-entry__verdict');
  const pill = await boxOf(verdict);
  expectSame(pill.height, BADGE_HEIGHT, 'verdict height');
  await expectTextInside(verdict);
  expect(pill.x, 'pill starts after the duration').toBeGreaterThanOrEqual(
    await rightEdge(row.locator('.debug-entry__dur')),
  );
  expect(pill.x + pill.width, 'pill ends before the sizes').toBeLessThanOrEqual(
    (await boxOf(row.locator('.debug-entry__sizes'))).x,
  );
  const call = row.locator('.debug-entry__call');
  const cut = await call.evaluate((element) => element.scrollWidth - element.clientWidth);
  expect(cut, 'cut off the call name').toBeLessThanOrEqual(0);
  const { height } = await boxOf(call);
  const line = await boxOf(row.locator('.debug-entry__attempt'));
  expect(height, 'the call name stays on one line').toBeLessThan(2 * line.height);
});

test('on a phone the run history shows the icon and hides the word', async ({ openSurface }) => {
  const page = await openSurface(SETUP, aiSection(PHONE));
  await openRunHistory(page);
  await settle(page, SETUP.theme);

  const row = page.locator('.run-history-month__list .run-history-month__row').first();
  const icon = row.locator('.run-history-month__status-icon');
  await expect(icon).toBeVisible();
  await expect(icon).toHaveCSS('color', await resolveColour(icon, 'var(--success)'));
  const word = await boxOf(row.locator('.run-history-month__status-word'));
  expect(word.width, 'word width').toBeLessThanOrEqual(1);
  expect(word.height, 'word height').toBeLessThanOrEqual(1);
});

test('directory filters are as tall as the search field', async ({ openSurface }) => {
  const page = await openSurface(SETUP, directory(DESKTOP));
  const filters = page.locator('app-feed-directory-filter-pill button');
  await expect(filters.first()).toBeVisible();
  await settle(page, SETUP.theme);

  const { height } = await boxOf(page.locator('app-feed-directory-section input.query'));
  await expectHeightOfAll(filters, height, 'directory filter');
});

test('directory categories and scope picks are compact', async ({ openSurface }) => {
  const rows = await openSurface(SETUP, directory(DESKTOP));
  const category = rows.locator('app-feed-directory-row .chip');
  await expectHeightOfAll(category, COMPACT_HEIGHT, 'category');
  await category.first().click();
  await expect(category.first()).toHaveCSS(
    'color',
    await resolveColour(category.first(), 'var(--accent)'),
  );

  const picker = await openSurface(SETUP, directory(DESKTOP, []));
  await picker.locator('[data-test=countries] label.opt').first().locator('input').check();
  const pick = picker.locator('app-feed-directory-scope-picker .chip');
  await expectHeightOfAll(pick, COMPACT_HEIGHT, 'scope pick');
  await expect(pick).toHaveCSS('color', await resolveColour(pick, 'var(--accent)'));
});

for (const viewport of [DESKTOP, PHONE]) {
  test(`feed row tags are compact in an unchanged row at ${viewport.width}px`, async ({
    openSurface,
  }) => {
    const untagged = await openSurface(SETUP, organise(viewport, []));
    await openFeedList(untagged);
    await settle(untagged, SETUP.theme);
    const plainRow = await boxOf(untagged.locator('app-organise-feed-row .row'));

    const page = await openSurface(SETUP, organise(viewport, ['Technology', LONG_NAME]));
    await openFeedList(page);
    await settle(page, SETUP.theme);

    await expectHeightOfAll(page.locator('app-organise-feed-row .pill'), COMPACT_HEIGHT, 'tag');
    const row = await boxOf(page.locator('app-organise-feed-row .row'));
    expectSame(row.height, plainRow.height, 'row height');
  });
}

for (const viewport of [DESKTOP, PHONE]) {
  test(`Unsaved changes is a chip at ${viewport.width}px`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, retention(viewport));
    await changeRetention(page);
    const unsaved = page.locator('app-settings-save-bar .unsaved');
    await expect(unsaved).toBeVisible();
    await settle(page, SETUP.theme);

    expectSame((await boxOf(unsaved)).height, CHIP_HEIGHT, 'Unsaved changes height');
    const [dot, text] = await Promise.all([
      boxOf(unsaved.locator('.pulse')),
      visibleTextSpan(unsaved),
    ]);
    expectSame(text.left - (dot.x + dot.width), 8, 'space after the dot');
  });
}

test('a translated Unsaved changes stays whole on a phone', async ({ openSurface }) => {
  for (const language of ['de', 'fr', 'es']) {
    const surface = retention(PHONE);
    const page = await openSurface(SETUP, {
      ...surface,
      storage: { 'sfr.lang': language },
      profile: { ...surface.profile, locale: language },
    });
    await changeRetention(page);
    await expect(page.locator('html')).toHaveAttribute('lang', language);
    await settle(page, SETUP.theme);

    const label = page.locator('app-settings-save-bar .pill-label');
    const cut = await label.evaluate((element) => element.scrollWidth - element.clientWidth);
    expect(cut, `cut off in ${language}`).toBeLessThanOrEqual(0);
  }
});

test('In use stands out from its selected row', async ({ openSurface }) => {
  const page = await openSurface(SETUP, aiSection(DESKTOP));
  const row = page.locator('app-ai-model-row .is-in-use');
  const inUse = row.getByText('In use', { exact: true });
  await expect(inUse).toBeVisible();
  await settle(page, SETUP.theme);

  await expect(inUse).toHaveCSS('color', await resolveColour(inUse, 'var(--success)'));
  await expect(inUse).toHaveCSS('background-color', await resolveColour(inUse, 'var(--surface-1)'));
  await expect(inUse).not.toHaveCSS(
    'background-color',
    await row.evaluate((element) => getComputedStyle(element).backgroundColor),
  );
});

/** The contrast of the pill's text on its fill, painted over each of `grounds`. */
async function contrastOver(pill: Locator, grounds: string[]): Promise<number[]> {
  return pill.evaluate((element, colours) => {
    const context = document.createElement('canvas').getContext('2d', {
      willReadFrequently: true,
    })!;
    const paint = (layers: string[]): number[] => {
      for (const layer of layers) {
        context.fillStyle = layer;
        context.fillRect(0, 0, 1, 1);
      }
      return [...context.getImageData(0, 0, 1, 1).data].slice(0, 3);
    };
    const luminance = (channels: number[]): number => {
      const [red, green, blue] = channels
        .map((channel) => channel / 255)
        .map((part) => (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));
      return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    };
    const { color, backgroundColor } = getComputedStyle(element);
    return colours.map((ground) => {
      const [darker, lighter] = [
        luminance(paint([ground, backgroundColor])),
        luminance(paint([ground, backgroundColor, color])),
      ].sort((left, right) => left - right);
      return (lighter + 0.05) / (darker + 0.05);
    });
  }, grounds);
}

const SURFACES = ['--surface-0', '--surface-1', '--surface-2'];

for (const theme of ['graphite', 'classic'] as const) {
  for (const mode of ['light', 'dark']) {
    const setup: Setup = { theme, step: 100 };
    const surface: Surface = { ...aiSection(DESKTOP), storage: { 'sfr.theme': mode } };

    test(`a filled pill is readable on every surface in ${theme} ${mode}`, async ({
      openSurface,
    }) => {
      const page = await openSurface(setup, surface);
      const scoring = page.locator('app-ai-model-row .line:not(.is-in-use) .app-pill-filled');
      await expect(scoring).toBeVisible();
      await settle(page, theme);

      const grounds = await Promise.all(
        SURFACES.map((token) => resolveColour(scoring, `var(${token})`)),
      );
      for (const [index, contrast] of (await contrastOver(scoring, grounds)).entries()) {
        expect(contrast, `contrast on ${SURFACES[index]}`).toBeGreaterThanOrEqual(4.5);
      }
    });

    test(`the badges are readable on the model row in use in ${theme} ${mode}`, async ({
      openSurface,
    }) => {
      const page = await openSurface(setup, surface);
      const row = page.locator('app-ai-model-row .line.is-in-use');
      const badges = row.locator('.app-pill-badge');
      await expect(badges).toHaveCount(2);
      await settle(page, theme);

      const ground = await row.evaluate((element) => getComputedStyle(element).backgroundColor);
      for (const badge of await badges.all()) {
        const [contrast] = await contrastOver(badge, [ground]);
        expect(contrast, await badge.innerText()).toBeGreaterThanOrEqual(4.5);
      }
    });
  }
}

for (const theme of ['graphite', 'classic'] as const) {
  for (const mode of ['light', 'dark']) {
    test(`a sharer is readable on a hovered mini card in ${theme} ${mode}`, async ({
      openSurface,
    }) => {
      const page = await openSurface(
        { theme, step: 100 },
        {
          ...sharedStory(['Ann']),
          viewport: DESKTOP,
          storage: { 'sfr.layout': 'magazine', 'sfr.theme': mode },
        },
      );
      await page.locator('app-story-sources .toggle').first().click();
      const mini = page.locator('.mini', { has: page.locator('.sharer') });
      await mini.locator('.face').hover();
      await expect(mini).toHaveCSS('background-color', await resolveColour(mini, 'var(--border)'));
      await settle(page, theme);

      const sharer = mini.locator('.sharer');
      const contrast = await contrastOverBrightest(sharer, await shootBeside(sharer, 4));
      expect(contrast).toBeGreaterThanOrEqual(4.5);
    });
  }
}

for (const touch of [false, true]) {
  const pointer = touch ? 'touch' : 'a fine pointer';
  test(`a user filter is a control pill and keeps its size when selected, on ${pointer}`, async ({
    openSurface,
  }) => {
    const page = await openSurface(SETUP, { ...adminUsers(touch ? PHONE : DESKTOP), touch });
    const filter = page.locator('app-admin-users .filters button').nth(1);
    await expect(filter).toBeVisible();
    await settle(page, SETUP.theme);
    const before = await boxOf(filter);
    if (touch) expect(before.height).toBeGreaterThanOrEqual(TAP_TARGET);
    else expectSame(before.height, CONTROL_HEIGHT, 'filter height');

    await filter.click();
    await expect(filter).toHaveCSS('color', await resolveColour(filter, 'var(--accent)'));

    const after = await boxOf(filter);
    expectSame(after.width, before.width, 'width');
    expectSame(after.height, before.height, 'height');
  });
}
