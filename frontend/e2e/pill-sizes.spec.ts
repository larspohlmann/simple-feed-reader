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
import { makeTag } from '../src/app/reader/testing/tag.factory';
import { boxOf, rightEdge } from './support/geometry';
import {
  ONE_ENTRY,
  openArticle,
  stubArticle,
  stubMagazine,
  stubTaggedMagazine,
  stubTrending,
  TAGS,
} from './support/icon-rows';
import { entryWire, stubEntryStates } from './support/reader';

/** #2877: pills of one size match on screen, whatever they say and whichever component holds them. */
const SETUP: Setup = { theme: 'graphite', step: 100 };
const BADGE_HEIGHT = 18.5;
const COMPACT_HEIGHT = 22.5;
const CHIP_HEIGHT = 29.5;
const NARROW_PHONE = { width: 320, height: 700 };

const expectSame = nearWithin(0.1);

const HEADER: Surface = { viewport: PHONE, stub: stubTaggedMagazine, path: '/' };

const LONG_NAME = 'A name as long as the server takes, and longer '.repeat(3).slice(0, 100);

const copiesNamed = (sources: string[]) =>
  sources.map((source, index) =>
    entryWire({ id: index + 2, title: 'One', source, subscriptionId: index + 2 }),
  );

/** An entry with a pill of every kind, and more copies than its footer names. */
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
        aStoryArticle({ id: 602, source: 'Outlet 602' }),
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

interface BadgeCase {
  name: string;
  surface: Surface;
  open?: (page: Page) => Promise<void>;
  badge: string;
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
];

for (const { name, surface, open, badge, line } of BADGE_CASES) {
  test(`a badge does not make its line taller: ${name}`, async ({ openSurface }) => {
    const page = await openSurface(SETUP, surface);
    await open?.(page);
    const pill = page.locator(badge).first();
    await expect(pill).toBeVisible();
    await settle(page, SETUP.theme);
    expectSame((await boxOf(pill)).height, BADGE_HEIGHT, 'badge height');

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
    return document.elementFromPoint(left + width / 2, top - 5) === element;
  });
  expect(hitsPill, '5px above the pill').toBe(true);
});
