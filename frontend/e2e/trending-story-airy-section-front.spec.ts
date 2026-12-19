import { expect, Locator, Page, test } from '@playwright/test';
import { presetLocalStorage, signInWithLayout, stubMePreferences } from './support/auth';
import { entryWire, oneFeedJson, stubEntryStates } from './support/reader';
import type { TrendingResponseDto } from '../src/app/reader/trending/trending-page';
import type { StoryPageDto } from '../src/app/reader/trending/trending.models';

/** The Trending list is stubbed so the spec owns the stories it asserts on (#2329). */
const TITLE = 'Hafenarbeiter in Hamburg streiken';
const SYNOPSIS =
  'Die Hafenarbeiter in Hamburg haben am Morgen die Arbeit niedergelegt. Der Containerumschlag ' +
  'steht still, die Reedereien leiten Schiffe nach Bremerhaven und Rotterdam um, und die ' +
  'Gewerkschaft kündigt an, den Streik bis zum Wochenende fortzusetzen.';
const STORY_IDS = [601, 602, 603];
const leadOf = (id: number) =>
  entryWire({ id: id * 10, title: `Fixture lead article ${id}`, source: `Fixture lead ${id}` });

/** The widest counts the foot can carry: three-digit counts, rising, in the longest wording (es). */
interface Counts {
  readonly outletCount: number;
  readonly shareCount: number;
  readonly rising: boolean;
}
const TYPICAL_COUNTS: Counts = { outletCount: 33, shareCount: 10, rising: false };
const WIDEST_COUNTS: Counts = { outletCount: 123, shareCount: 123, rising: true };

function trending(counts: Counts): TrendingResponseDto {
  return {
    window: 'day',
    builtAt: '2026-11-18T08:00:00Z',
    stories: STORY_IDS.map((id) => ({
      id,
      title: id === 601 ? TITLE : `Fixture story ${id}`,
      synopsis: id === 601 ? SYNOPSIS : null,
      followed: false,
      viewed: false,
      ...counts,
      createdAt: '2026-11-17T08:00:00Z',
      lastAddedAt: '2026-11-18T07:00:00Z',
      leadEntryId: leadOf(id).id,
      articles: [{ ...leadOf(id), shares: [] }],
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
      outletCount: 33,
      shareCount: 10,
      followed: false,
      createdAt: '2026-11-17T08:00:00Z',
      lastAddedAt: '2026-11-18T07:00:00Z',
    },
    memberCount: 1,
    unreadCount: 1,
    outletCount: 33,
    shareCount: 10,
    lastOpenedAt: null,
    newEntryIds: [],
  };
}

interface Opening {
  readonly magazineStyle: 'airy' | 'boxed';
  readonly counts?: Counts;
  readonly lang?: string;
}

async function openTrending(page: Page, opening: Opening): Promise<void> {
  const { magazineStyle, counts = TYPICAL_COUNTS, lang = 'en' } = opening;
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
    (route) => route.fulfill({ status: 200, json: trending(counts) }),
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
  await page.route(
    (url) => url.pathname === '/api/trending/followed',
    (route) => route.fulfill({ status: 200, json: { stories: [] } }),
  );
  await stubMePreferences(page, () => ({ magazineStyle }));
  await presetLocalStorage(page, { 'sfr.theme': 'light' });
  test.skip(
    !(await signInWithLayout(page, 'magazine')),
    'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
  );
  await page.evaluate((language) => localStorage.setItem('sfr.lang', language), lang);
  await page.goto('/?view=trending&window=day');
  await expect(page.locator('app-story-title .title').first()).toHaveText(TITLE);
}

const style = (locator: Locator, property: string) =>
  locator.evaluate((element, name) => getComputedStyle(element).getPropertyValue(name), property);

const airyTitles = (page: Page) => page.locator('.rows.magazine.airy app-story-title');

test.describe('the trending story header in the airy magazine (#3082)', () => {
  test.describe('desktop', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test('draws no card, closes on a hairline and centres the title', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const title = airyTitles(page).first();

      expect(await style(title, 'border-top-width')).toBe('0px');
      expect(await style(title, 'background-image')).toBe('none');
      expect(await style(title, 'border-bottom-style')).toBe('solid');
      expect(await style(title.locator('.title'), 'text-align')).toBe('center');
    });

    test('the ornament rule takes the place of the block divider above a story', async ({
      page,
    }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const slot = page.locator('.rows.magazine.airy .row-slot-inner:has(app-story-title)').nth(1);

      expect(await style(slot, 'border-top-width')).toBe('0px');
    });

    test('Follow and Hide draw no ring or fill at rest', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const follow = airyTitles(page).first().locator('app-story-actions button').first();

      expect(await style(follow, 'border-top-width')).toBe('0px');
      expect(await style(follow, 'background-image')).toBe('none');
    });

    test('the expanded synopsis is italic, left-aligned and centred in the column', async ({
      page,
    }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const title = airyTitles(page).first();
      await title.locator('.synopsis-toggle').click();
      const synopsis = title.locator('.synopsis');

      expect(await style(synopsis, 'text-align')).toBe('start');
      expect(await style(synopsis, 'font-style')).toBe('italic');
      const row = (await title.locator('.synopsis-row').boundingBox())!;
      const text = (await synopsis.boundingBox())!;
      const leftGap = text.x - row.x;
      const rightGap = row.x + row.width - (text.x + text.width);
      expect(Math.abs(leftGap - rightGap)).toBeLessThanOrEqual(1);
      expect(leftGap).toBeGreaterThan(0);
    });

    test('a story without a synopsis shows no synopsis row', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });

      await expect(airyTitles(page).nth(1).locator('.synopsis-row')).toHaveCount(0);
    });

    test('the boxed magazine keeps its card', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'boxed' });
      const title = page.locator('.rows.magazine app-story-title').first();

      expect(await style(title, 'border-top-width')).toBe('1px');
      expect(await style(title.locator('.title'), 'text-align')).not.toBe('center');
    });

    test("the story page's own header keeps its card", async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      await page.getByRole('link', { name: TITLE }).click();
      const header = page.locator('app-story-layer app-story-title');
      await expect(header).toContainText(TITLE);
      await expect(page.locator('app-story-layer .rows.magazine.airy')).toBeVisible();

      expect(await style(header, 'border-top-width')).toBe('1px');
      expect(await style(header.locator('.title'), 'text-align')).not.toBe('center');
    });
  });

  test.describe('phone', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('keeps the title at the base size and names the counts in words', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy' });
      const title = airyTitles(page).first();
      const baseSize = await title.locator('.title').evaluate((element) => {
        const probe = document.createElement('span');
        probe.style.fontSize = 'var(--fs-base)';
        element.append(probe);
        const size = getComputedStyle(probe).fontSize;
        probe.remove();
        return size;
      });

      expect(await style(title.locator('.title'), 'font-size')).toBe(baseSize);
      await expect(title.locator('app-story-source-count .number').first()).toBeHidden();
    });
  });

  test.describe('narrow phone', () => {
    test.use({ viewport: { width: 360, height: 780 } });

    test('the widest counts and the actions stay inside the column', async ({ page }) => {
      await openTrending(page, { magazineStyle: 'airy', counts: WIDEST_COUNTS, lang: 'es' });
      const foot = airyTitles(page).first().locator('.story-foot');
      const column = (await foot.boundingBox())!;

      for (const part of await foot.locator('app-story-source-count, button').all()) {
        const box = (await part.boundingBox())!;
        expect(box.x).toBeGreaterThanOrEqual(column.x - 0.5);
        expect(box.x + box.width).toBeLessThanOrEqual(column.x + column.width + 0.5);
      }
    });
  });
});
