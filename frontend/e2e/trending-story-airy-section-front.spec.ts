import { expect, Locator, Page, test } from '@playwright/test';
import {
  ACCOUNT_PREFERENCES,
  presetLocalStorage,
  signInWithLayout,
  stubMePreferences,
} from './support/auth';
import { resolveColour } from './support/colour';
import { expectTheme, measureToken, type ThemeName } from './support/first-line';
import { boxOf } from './support/geometry';
import { entryWire, oneFeedJson, stubEntryStates } from './support/reader';
import { fontSizeOf, linesAtSize, linesOf } from './support/title-fit';
import { aFollowedStoryWire } from '../src/testing/entry-testing';
import type { TrendingResponseDto } from '../src/app/reader/trending/trending-page';
import type { StoryPageDto, TrendingStoryDto } from '../src/app/reader/trending/trending.models';

/** The Trending list is stubbed so the spec owns the stories it asserts on (#2329). */
const TITLE = 'Hafenarbeiter in Hamburg streiken';
const SYNOPSIS =
  'Die Hafenarbeiter in Hamburg haben am Morgen die Arbeit niedergelegt. Der Containerumschlag ' +
  'steht still, die Reedereien leiten Schiffe nach Bremerhaven und Rotterdam um, und die ' +
  'Gewerkschaft kündigt an, den Streik bis zum Wochenende fortzusetzen.';
const STORY_IDS = [601, 602, 603];
const leadOf = (id: number) =>
  entryWire({ id: id * 10, title: `Fixture lead article ${id}`, source: `Fixture lead ${id}` });

const SHORT_TITLE = 'Fire in Brazil';
const LONG_TITLE = 'Russia strikes Kyiv after Christmas ceasefire ends, cutting water and power';
/** 148 characters: three lines in a desktop column at a smaller step. */
const DESKTOP_TITLE =
  'Russia strikes Kyiv after Christmas ceasefire ends, cutting water and power to hundreds of ' +
  'thousands of households while negotiators in Geneva argue';
/** 190 characters: more than three lines even at the smallest step. */
const ENDLESS_TITLE =
  'Russia strikes Kyiv after Christmas ceasefire ends, cutting water and power to hundreds of ' +
  'thousands of households while negotiators in Geneva argue over who broke the truce first ' +
  'and what follows';

type Counts = Pick<
  TrendingStoryDto,
  'outletCount' | 'shareCount' | 'memberCount' | 'rising' | 'newSourceCount'
>;
const TYPICAL_COUNTS: Counts = {
  outletCount: 33,
  shareCount: 10,
  memberCount: 24,
  rising: false,
  newSourceCount: 0,
};
/** The widest counts the story header can carry: three-digit counts in the longest wording (es). */
const WIDEST_COUNTS: Counts = {
  outletCount: 123,
  shareCount: 123,
  memberCount: 123,
  rising: false,
  newSourceCount: 0,
};

type Dates = Pick<TrendingStoryDto, 'createdAt' | 'lastAddedAt'>;
const RECENT_DATES: Dates = {
  createdAt: '2026-11-17T08:00:00Z',
  lastAddedAt: '2026-11-18T07:00:00Z',
};
/** Ages of three digits of days, so the date line cannot fit on one line of a narrow phone. */
const OLD_DATES: Dates = {
  createdAt: '2026-01-01T08:00:00Z',
  lastAddedAt: '2026-01-02T07:00:00Z',
};

/** `otherTitles` names the stories after the first, which keeps TITLE. */
function trending(
  counts: Counts,
  dates: Dates,
  otherTitles: readonly string[],
): TrendingResponseDto {
  return {
    window: 'day',
    builtAt: '2026-11-18T08:00:00Z',
    stories: STORY_IDS.map((id, index) => ({
      id,
      title: index === 0 ? TITLE : (otherTitles[index - 1] ?? `Fixture story ${id}`),
      synopsis: id === 601 ? SYNOPSIS : null,
      followed: false,
      viewed: false,
      ...counts,
      ...dates,
      leadEntryId: leadOf(id).id,
      articles: [{ ...leadOf(id), shares: [] }],
      posts: [],
    })),
  };
}

function storyPage(id: number): StoryPageDto {
  return {
    entries: [leadOf(id)],
    nextCursor: null,
    story: {
      id,
      title: TITLE,
      synopsis: SYNOPSIS,
      outletCount: TYPICAL_COUNTS.outletCount,
      shareCount: TYPICAL_COUNTS.shareCount,
      memberCount: TYPICAL_COUNTS.memberCount,
      followed: false,
      createdAt: '2026-11-17T08:00:00Z',
      lastAddedAt: '2026-11-18T07:00:00Z',
    },
    memberCount: TYPICAL_COUNTS.memberCount,
    unreadCount: 1,
    unreadEntryIds: [leadOf(id).id],
    outletCount: TYPICAL_COUNTS.outletCount,
    shareCount: TYPICAL_COUNTS.shareCount,
    lastOpenedAt: null,
    newEntryIds: [],
  };
}

/** Counts that leave room for two icons beside them on a 390px phone at 120% text size, but not for three. */
const TIGHT_COUNTS: Counts = {
  outletCount: 15,
  shareCount: 19,
  memberCount: 28,
  rising: false,
  newSourceCount: 0,
};
const RISING_COUNTS: Counts = {
  outletCount: 7,
  shareCount: 3,
  memberCount: 12,
  rising: true,
  newSourceCount: 4,
};
const WIDEST_RISING_COUNTS: Counts = { ...WIDEST_COUNTS, rising: true, newSourceCount: 123 };

/** Keeps the follows of the test itself, with the digest on, so a followed story shows its envelope. */
async function stubFollowing(page: Page): Promise<void> {
  const followed = new Set<number>();
  await page.route(
    (url) => /^\/api\/trending\/stories\/\d+\/follow$/.test(url.pathname),
    (route) => {
      const id = Number(new URL(route.request().url()).pathname.split('/').at(-2));
      if (route.request().method() === 'DELETE') followed.delete(id);
      else followed.add(id);
      return route.fulfill({ status: 204 });
    },
  );
  await page.route(
    (url) => url.pathname === '/api/trending/followed',
    (route) =>
      route.fulfill({
        json: {
          stories: [...followed].map((id) => aFollowedStoryWire({ id, headline: TITLE })),
        },
      }),
  );
}

interface Opening {
  readonly layout?: 'magazine' | 'list';
  readonly magazineStyle?: 'airy' | 'boxed';
  readonly counts?: Counts;
  readonly dates?: Dates;
  readonly lang?: string;
  readonly digestOn?: boolean;
  readonly textSize?: number;
  readonly otherTitles?: readonly string[];
  readonly theme?: ThemeName;
}

async function openTrending(page: Page, opening: Opening): Promise<void> {
  const {
    layout = 'magazine',
    magazineStyle = 'airy',
    counts = TYPICAL_COUNTS,
    dates = RECENT_DATES,
    lang = 'en',
    digestOn = false,
    textSize = 100,
    otherTitles = [],
    theme = 'classic',
  } = opening;
  await stubEntryStates(page, STORY_IDS.map(leadOf));
  await page.route(
    (url) => url.pathname === '/api/subscriptions',
    (route) =>
      route.request().method() === 'GET'
        ? route.fulfill({ json: oneFeedJson('Fixture feed') })
        : route.fallback(),
  );
  await page.route(
    (url) => url.pathname === '/api/trending',
    (route) => route.fulfill({ status: 200, json: trending(counts, dates, otherTitles) }),
  );
  await page.route(
    (url) => /^\/api\/trending\/stories\/\d+\/opened$/.test(url.pathname),
    (route) => route.fulfill({ status: 204 }),
  );
  await page.route(
    (url) => /^\/api\/entries\/trending-stories\/\d+$/.test(url.pathname),
    (route) => {
      const id = Number(new URL(route.request().url()).pathname.split('/').pop());
      return route.fulfill({ status: 200, json: storyPage(id) });
    },
  );
  await stubFollowing(page);
  await stubMePreferences(page, () => ({
    magazineStyle,
    theme,
    digest: { ...ACCOUNT_PREFERENCES.digest, enabled: digestOn },
  }));
  await presetLocalStorage(page, { 'sfr.theme': 'light', 'sfr.textSize': String(textSize) });
  test.skip(
    !(await signInWithLayout(page, layout)),
    'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
  );
  await page.evaluate((language) => localStorage.setItem('sfr.lang', language), lang);
  await page.goto('/?view=trending&window=day');
  await expect(page.locator('app-story-title .title').first()).toHaveText(TITLE);
}

type Box = Awaited<ReturnType<typeof boxOf>>;

function expectInsideColumn(box: Box, column: Box): void {
  expect(box.x).toBeGreaterThanOrEqual(column.x - 0.5);
  expect(box.x + box.width).toBeLessThanOrEqual(column.x + column.width + 0.5);
}

async function expectOnOneLine(foot: Locator): Promise<void> {
  const longLabel = 'app-story-source-count:not(.short-window) .window';
  const shortLabel = '.short-window:not(.bare-numbers) .window-short';
  const middles: number[] = [];
  for (const part of await foot.locator(`${longLabel}, ${shortLabel}, .count, button`).all()) {
    const box = await boxOf(part);
    middles.push(box.y + box.height / 2);
  }
  expect(Math.max(...middles) - Math.min(...middles)).toBeLessThanOrEqual(2);
}

const airyTitles = (page: Page) => page.locator('.rows.magazine.airy app-story-title');
const storySlots = (page: Page) =>
  page.locator('.rows.magazine.airy .row-slot-inner:has(app-story-title)');

test.describe('the trending story header in the airy magazine (#3082)', () => {
  test.describe('desktop', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test('draws no card, closes on a hairline and centres the title', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const title = airyTitles(page).first();

      await expect(title).toHaveCSS('border-top-width', '0px');
      await expect(title).toHaveCSS('background-image', 'none');
      await expect(title).toHaveCSS('border-bottom-style', 'solid');
      await expect(title.locator('.title')).toHaveCSS('text-align', 'center');
    });

    test('a page-coloured band takes the place of the block divider above a story (#3091)', async ({
      page,
    }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const slot = storySlots(page).nth(1);
      const bandWidth = await measureToken(slot, 'var(--space-5)');

      await expect(slot).toHaveCSS('border-top-width', `${bandWidth}px`);
      await expect(slot).toHaveCSS(
        'border-top-color',
        await resolveColour(slot, 'var(--surface-0)'),
      );
      await expect(storySlots(page).first()).toHaveCSS('border-top-width', '0px');
    });

    test('Follow and Hide draw no ring or fill at rest', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const follow = airyTitles(page).first().locator('app-story-actions button').first();

      await expect(follow).toHaveCSS('border-top-width', '0px');
      await expect(follow).toHaveCSS('background-image', 'none');
    });

    test('the expanded synopsis is italic and centred, as on the story page (#3106)', async ({
      page,
    }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const title = airyTitles(page).first();
      await title.locator('.synopsis-toggle').click();
      await expect(title.locator('.synopsis-row')).toHaveClass(/expanded/);
      const synopsis = title.locator('.synopsis');

      await expect(synopsis).toHaveCSS('text-align', 'center');
      await expect(synopsis).toHaveCSS('font-style', 'italic');
      const row = await boxOf(title.locator('.synopsis-row'));
      const text = await boxOf(synopsis);
      const leftGap = text.x - row.x;
      const rightGap = row.x + row.width - (text.x + text.width);
      expect(Math.abs(leftGap - rightGap)).toBeLessThanOrEqual(1);
      expect(leftGap).toBeGreaterThan(0);
    });

    test('a story without a synopsis shows no synopsis row', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });

      await expect(airyTitles(page).nth(1).locator('.synopsis-row')).toHaveCount(0);
    });

    test('the boxed magazine keeps its card around a centred front (#3096)', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'boxed' });
      const title = page.locator('.rows.magazine app-story-title').first();

      await expect(title).toHaveCSS('border-top-width', '1px');
      await expect(title.locator('.title')).toHaveCSS('text-align', 'center');
    });

    test("the story page's own header is the same section front (#3094)", async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      await expect(airyTitles(page).first().locator('app-story-source-count .window')).toHaveText(
        'Last 24 h:',
      );
      await page.getByRole('link', { name: TITLE }).click();
      const header = page.locator('app-story-layer app-story-title');
      await expect(header).toContainText(TITLE);
      await expect(page.locator('app-story-layer .rows.magazine.airy')).toBeVisible();

      await expect(header).toHaveCSS('border-top-width', '0px');
      await expect(header).toHaveCSS('background-image', 'none');
      await expect(header.locator('.title')).toHaveCSS('text-align', 'center');
      await expect(header.locator('app-story-source-count')).toBeVisible();
      await expect(header.locator('app-story-source-count .window')).toHaveCount(0);
    });
  });

  test.describe('phone', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('sets the title above the hero and names the counts in words (#3093)', async ({
      page,
    }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const title = airyTitles(page).first();
      const phoneSize = await measureToken(
        title.locator('.title'),
        'calc((var(--fs-xl) + var(--fs-2xl)) / 2)',
      );
      const heroSize = await measureToken(title.locator('.title'), 'var(--fs-xl)');

      expect(phoneSize).toBeGreaterThan(heroSize);
      await expect(title.locator('.title')).toHaveCSS('font-size', `${phoneSize}px`);
      await expect(title.locator('app-story-source-count .number').first()).toBeHidden();
    });

    test.describe('the label before the counts (#3279)', () => {
      const footOf = (page: Page) => airyTitles(page).first().locator('.story-foot');
      const shortLabelOf = (page: Page) => footOf(page).locator('.window-short');

      test('shortens only while the envelope needs the room, and the row keeps its height', async ({
        page,
      }) => {
        await openTrending(page, { counts: TIGHT_COUNTS, digestOn: true, textSize: 120 });
        const foot = footOf(page);
        const before = await boxOf(foot);
        await expect(shortLabelOf(page)).toBeHidden();

        await foot.getByRole('button', { name: 'Follow story' }).click();
        await expect(foot.getByRole('button', { name: 'Include in digest' })).toBeVisible();
        await expect(shortLabelOf(page)).toBeVisible();
        await expect(shortLabelOf(page)).toHaveText('24h');
        expect((await boxOf(foot)).height).toBe(before.height);

        await foot.getByRole('button', { name: 'Unfollow story' }).click();
        await expect(foot.getByRole('button', { name: 'Include in digest' })).toHaveCount(0);
        await expect(shortLabelOf(page)).toBeHidden();
      });

      test('stays long on a followed story whose counts leave room', async ({ page }) => {
        await openTrending(page, { digestOn: true });
        const foot = footOf(page);

        await foot.getByRole('button', { name: 'Follow story' }).click();
        await expect(foot.getByRole('button', { name: 'Include in digest' })).toBeVisible();

        await expect(shortLabelOf(page)).toBeHidden();
      });
    });

    test.describe('the new sources of a rising story (#3287)', () => {
      for (const textSize of [100, 120]) {
        test(`stand in the flame's colour, on one line with the buttons at ${textSize}% text, also once followed`, async ({
          page,
        }) => {
          await openTrending(page, { counts: RISING_COUNTS, digestOn: true, textSize });
          const title = airyTitles(page).first();
          const foot = title.locator('.story-foot');
          const newSources = foot.locator('.new-sources');
          const flame = title.locator('.lead .rising');

          await expect(flame).toHaveAttribute('title', 'Rising');
          await expect(newSources).toHaveText('+4 in 2 h');
          await expect(newSources).toHaveCSS(
            'color',
            await flame.evaluate((element) => getComputedStyle(element).color),
          );
          await expectOnOneLine(foot);

          await foot.getByRole('button', { name: 'Follow story' }).click();
          await expect(foot.getByRole('button', { name: 'Include in digest' })).toBeVisible();

          await expect(newSources).toBeVisible();
          await expectOnOneLine(foot);
        });
      }

      test('keep their words where sources and shares turn to numbers', async ({ page }) => {
        await openTrending(page, { counts: RISING_COUNTS, digestOn: true, textSize: 120 });
        const foot = airyTitles(page).first().locator('.story-foot');
        await foot.getByRole('button', { name: 'Follow story' }).click();

        await expect(foot.locator('.number')).toHaveText(['7', '3']);
        await expect(foot.locator('.number').first()).toBeVisible();
        await expect(foot.locator('.number').last()).toBeVisible();
        await expect(foot.locator('.window-short')).toBeVisible();
        await expect(foot.locator('.new-sources')).toBeVisible();
      });
    });
  });

  test.describe('a long headline (#3287)', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    const headlines = (page: Page) => airyTitles(page).locator('.title');

    test('steps down until it fits three lines, a short one keeps its size', async ({ page }) => {
      await openTrending(page, { textSize: 120, otherTitles: [LONG_TITLE, SHORT_TITLE] });
      const long = headlines(page).nth(1);
      const short = headlines(page).nth(2);
      await expect(short).toHaveText(SHORT_TITLE);
      const phoneSize = await measureToken(short, 'calc((var(--fs-xl) + var(--fs-2xl)) / 2)');

      expect(await fontSizeOf(short)).toBeCloseTo(phoneSize, 1);
      await expect.poll(() => fontSizeOf(long)).toBeLessThan(phoneSize);
      expect(await linesOf(long)).toBeLessThanOrEqual(3);
    });

    test('stops at the smallest step and cuts nothing off', async ({ page }) => {
      await openTrending(page, { textSize: 120, otherTitles: [ENDLESS_TITLE] });
      const endless = headlines(page).nth(1);
      await expect(endless).toHaveText(ENDLESS_TITLE);

      const smallest = await measureToken(endless, 'var(--fs-title-sm)');
      await expect.poll(() => fontSizeOf(endless)).toBeCloseTo(smallest, 1);
      expect(await linesOf(endless)).toBeGreaterThan(3);
      expect(
        await endless.evaluate((element) => ({
          x: element.scrollWidth - element.clientWidth,
          y: element.scrollHeight - element.clientHeight,
        })),
      ).toEqual({ x: 0, y: 0 });
      expectInsideColumn(await boxOf(endless), await boxOf(airyTitles(page).nth(1)));
    });

    test('is judged again when the column changes, without a resize loop error', async ({
      page,
    }) => {
      const errors: string[] = [];
      await page.exposeFunction('reportWindowError', (message: string) => errors.push(message));
      await page.addInitScript(() =>
        window.addEventListener('error', (event) => {
          void (window as unknown as { reportWindowError(text: string): void }).reportWindowError(
            event.message,
          );
        }),
      );
      // Short words, so a narrow column adds lines instead of widening to a long word.
      const words = 'Fire in Rio and in Lima and in Oslo too';
      await openTrending(page, { textSize: 120, otherTitles: [words] });
      const title = headlines(page).nth(1);
      await expect(title).toHaveText(words);
      const fullSize = await fontSizeOf(title);
      const smallest = await measureToken(title, 'var(--fs-title-sm)');
      const column = title.locator('..');
      // The phone's list header raises one of its own while the page loads.
      errors.length = 0;

      await column.evaluate((element) => (element.style.maxWidth = '130px'));
      await expect.poll(() => fontSizeOf(title)).toBeCloseTo(smallest, 1);
      await column.evaluate((element) => (element.style.maxWidth = ''));
      await expect.poll(() => fontSizeOf(title)).toBe(fullSize);

      expect(errors).toEqual([]);
    });

    test('keeps its size in the list layout', async ({ page }) => {
      await openTrending(page, {
        layout: 'list',
        textSize: 120,
        otherTitles: [LONG_TITLE, SHORT_TITLE],
      });
      const titles = page.locator('app-story-title .title');
      await expect(titles.nth(2)).toHaveText(SHORT_TITLE);

      expect(await fontSizeOf(titles.nth(1))).toBe(await fontSizeOf(titles.nth(2)));
    });
  });

  test.describe('a long headline on a desktop (#3287)', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    const SIZES = ['--fs-2xl', '--fs-xl', '--fs-title', '--fs-title-sm'].map(
      (token) => `var(${token})`,
    );

    for (const theme of ['graphite', 'classic'] as const) {
      for (const magazineStyle of ['airy', 'boxed'] as const) {
        test(`gains characters a line with each step in ${magazineStyle} ${theme}`, async ({
          page,
        }) => {
          await openTrending(page, { theme, magazineStyle, otherTitles: [DESKTOP_TITLE] });
          const title = page.locator('.rows.magazine app-story-title .title').nth(1);
          await expect(title).toHaveText(DESKTOP_TITLE);
          await expectTheme(page, theme);
          await page.evaluate(() => document.fonts.ready);

          await expect.poll(() => linesOf(title)).toBeLessThanOrEqual(3);
          const worn = await fontSizeOf(title);
          expect(worn).toBeGreaterThan(await measureToken(title, 'var(--fs-title-sm)'));
          for (const size of SIZES) {
            const isBigger = (await measureToken(title, size)) > worn;
            if (isBigger) expect(await linesAtSize(title, size), size).toBeGreaterThan(3);
          }
        });
      }
    }
  });

  test.describe('a long headline on a widening card (#3287)', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test('gets its size back once the card is wider than the title ever was', async ({ page }) => {
      // Three lines in the 680px column, more in every narrower one it stops at.
      const long = `${LONG_TITLE} to thousands of homes across the cap`;
      await openTrending(page, { otherTitles: [long] });
      const title = airyTitles(page).nth(1).locator('.title');
      await expect(title).toHaveText(long);
      const fullSize = await fontSizeOf(title);
      const card = airyTitles(page).nth(1);
      const widenTo = (width: number) =>
        card.evaluate(async (element, maxWidth) => {
          element.style.maxWidth = `${maxWidth}px`;
          for (let frame = 0; frame < 3; frame++) {
            await new Promise((resolve) => requestAnimationFrame(resolve));
          }
        }, width);
      const { width: fullWidth } = await boxOf(card);

      await widenTo(320);
      await expect.poll(() => fontSizeOf(title)).toBeLessThan(fullSize);
      for (let width = 340; width < fullWidth; width += 20) await widenTo(width);
      await widenTo(fullWidth);

      await expect.poll(() => fontSizeOf(title)).toBe(fullSize);
    });
  });

  test.describe('narrow phone', () => {
    test.use({ viewport: { width: 360, height: 780 } });

    test('a story with many sources and shares keeps one line at 120% text, also once followed (#3287)', async ({
      page,
    }) => {
      await openTrending(page, { counts: TIGHT_COUNTS, digestOn: true, textSize: 120 });
      const foot = airyTitles(page).first().locator('.story-foot');
      await expectOnOneLine(foot);

      await foot.getByRole('button', { name: 'Follow story' }).click();
      await expect(foot.getByRole('button', { name: 'Include in digest' })).toBeVisible();
      await expectOnOneLine(foot);

      await foot.getByRole('button', { name: 'Unfollow story' }).click();
      await expect(foot.getByRole('button', { name: 'Include in digest' })).toHaveCount(0);
      await expectOnOneLine(foot);
    });

    test('the widest counts and the actions stay inside the column', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy', counts: WIDEST_COUNTS, lang: 'es' });
      const foot = airyTitles(page).first().locator('.story-foot');
      const column = await boxOf(foot);

      for (const part of await foot.locator('.count, button').all()) {
        expectInsideColumn(await boxOf(part), column);
      }
    });

    test('the widest counts of a rising story stay inside the column (#3287)', async ({ page }) => {
      await openTrending(page, { counts: WIDEST_RISING_COUNTS, lang: 'es' });
      const foot = airyTitles(page).first().locator('.story-foot');
      await expect(foot.locator('.new-sources')).toHaveText('+123 en 2 h');
      const column = await boxOf(foot);

      for (const part of await foot.locator('.count, button').all()) {
        expectInsideColumn(await boxOf(part), column);
      }
    });

    test('the list layout keeps the words of the new sources in its narrow column (#3287)', async ({
      page,
    }) => {
      await openTrending(page, { layout: 'list', counts: RISING_COUNTS, textSize: 150 });
      const counts = page.locator('app-story-title app-story-source-count').first();
      await expect(counts.locator('.number').first()).toBeVisible();
      await expect(counts.locator('.new-sources')).toHaveText('+4 in 2 h');
      const column = await boxOf(counts);

      for (const part of await counts.locator('.count').all()) {
        expectInsideColumn(await boxOf(part), column);
      }
    });

    test('the list layout keeps a rising story on one line at 120% text, also once followed (#3287)', async ({
      page,
    }) => {
      await openTrending(page, {
        layout: 'list',
        counts: RISING_COUNTS,
        digestOn: true,
        textSize: 120,
      });
      const foot = page.locator('app-story-title .story-foot').first();
      await expect(foot.locator('.window-short')).toBeVisible();
      await expectOnOneLine(foot);

      await foot.getByRole('button', { name: 'Follow story' }).click();
      await expect(foot.getByRole('button', { name: 'Include in digest' })).toBeVisible();
      await expectOnOneLine(foot);
      await expect(foot.locator('.window-short')).toBeHidden();
      await expect(foot.locator('.window')).toHaveCSS('clip-path', 'inset(50%)');
    });

    test('the date line with the widest total wraps inside the column', async ({ page }) => {
      await openTrending(page, {
        magazineStyle: 'airy',
        counts: WIDEST_COUNTS,
        dates: OLD_DATES,
        lang: 'es',
      });
      const title = airyTitles(page).first();
      const dates = title.locator('app-story-dates');
      await expect(dates.locator('.total')).toHaveText('123 entradas');
      const column = await boxOf(title.locator('.story-foot'));
      const box = await boxOf(dates);
      const oneLine = await boxOf(dates.locator('.total'));

      expect(box.height).toBeGreaterThan(oneLine.height * 1.5);
      expectInsideColumn(box, column);
      expect(
        await dates.evaluate((element) => element.scrollWidth - element.clientWidth),
      ).toBeLessThanOrEqual(0);
    });

    test('the list layout cuts off none of the widest counts (#3214)', async ({ page }) => {
      await openTrending(page, { layout: 'list', counts: WIDEST_COUNTS, lang: 'es' });
      const counts = page.locator('app-story-title app-story-source-count').first();
      await expect(counts.locator('.words').last()).toHaveText('compartido 123 veces');
      const column = await boxOf(counts);

      for (const part of await counts.locator('.window-short, .count').all()) {
        expectInsideColumn(await boxOf(part), column);
      }
    });
  });
});
