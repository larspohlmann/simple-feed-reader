import { expect, Page, Request, test } from '@playwright/test';
import { signInWithLayout } from './support/auth';
import { entryWire } from './support/reader';
import type { EntryDto } from '../src/app/reader/models';
import type { TrendingResponseDto } from '../src/app/reader/trending/trending-page';
import type {
  StoryArticleDto,
  TrendingStoryDto,
  TrendingWindow,
} from '../src/app/reader/trending/trending.models';

/**
 * Stubs `GET /api/trending` and `/api/trending/hidden` so the spec owns every story it asserts on
 * (#2017): a fresh database has no snapshot, and the seeded account's real one changes every few minutes.
 * No card is opened and every Trending request is stubbed, so no state on the shared stack moves.
 */
const outlet = (id: number, source: string): StoryArticleDto => ({
  ...entryWire({ id, source, subscriptionId: id }),
  shares: [],
});

type FixtureStory = Pick<EntryDto, 'title'> &
  Pick<TrendingStoryDto, 'id' | 'leadEntryId' | 'outletCount' | 'viewed'>;

const story = (
  { id, leadEntryId, title, outletCount, viewed }: FixtureStory,
  others: StoryArticleDto[],
): TrendingStoryDto => ({
  id,
  title: `Fixture event ${id}`,
  synopsis: null,
  followed: false,
  outletCount,
  viewed,
  shareCount: 0,
  memberCount: 1 + others.length,
  rising: false,
  newSourceCount: 0,
  newSourcesSince: '2026-11-04T05:00:00Z',
  createdAt: '2026-11-03T08:00:00Z',
  lastAddedAt: '2026-11-04T07:00:00Z',
  leadEntryId,
  articles: [
    { ...entryWire({ id: leadEntryId, title, source: 'Fixture lead' }), shares: [] },
    ...others,
  ],
  posts: [],
});

const DAY: TrendingResponseDto = {
  window: 'day',
  builtAt: '2026-11-04T08:00:00Z',
  stories: [
    story(
      {
        id: 501,
        leadEntryId: 9001,
        title: 'Trending fixture day story',
        outletCount: 7,
        viewed: false,
      },
      [9002, 9003, 9004, 9005, 9006, 9007].map((id) => outlet(id, `Outlet ${id}`)),
    ),
    story(
      {
        id: 502,
        leadEntryId: 9011,
        title: 'Trending fixture opened story',
        outletCount: 3,
        viewed: true,
      },
      [outlet(9012, 'Outlet 9012')],
    ),
  ],
};

const WEEK: TrendingResponseDto = {
  window: 'week',
  builtAt: '2026-11-04T08:00:00Z',
  stories: [
    story(
      {
        id: 503,
        leadEntryId: 9021,
        title: 'Trending fixture week story',
        outletCount: 5,
        viewed: false,
      },
      [outlet(9022, 'Outlet 9022')],
    ),
  ],
};

async function stubTrending(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/trending',
    async (route) => {
      const window = new URL(route.request().url()).searchParams.get('window') as TrendingWindow;
      await route.fulfill({ status: 200, json: window === 'week' ? WEEK : DAY });
    },
  );
  await page.route(
    (url) => /^\/api\/trending\/hidden(\/\d+)?$/.test(url.pathname),
    (route) => route.fulfill({ status: 204 }),
  );
}

const trendingRequest = (window: TrendingWindow) => (request: Request) => {
  const url = new URL(request.url());
  return url.pathname === '/api/trending' && url.searchParams.get('window') === window;
};

const hideRequest = (request: Request) =>
  new URL(request.url()).pathname === '/api/trending/hidden' && request.method() === 'POST';

const unhideRequest = (request: Request) =>
  new URL(request.url()).pathname === '/api/trending/hidden/502' && request.method() === 'DELETE';

const slotOf = (page: Page, id: number) =>
  page.locator('.row-slot', { has: page.locator(`[data-entry-id="${id}"]`) });

for (const layout of ['magazine', 'list'] as const) {
  test(`Trending lists stories, lists the other sources, hides a story and switches the window (${layout})`, async ({
    page,
  }) => {
    await stubTrending(page);
    test.skip(
      !(await signInWithLayout(page, layout)),
      'seeded admin login unavailable (run app:e2e:seed-admin against the stack)',
    );

    const dayLoaded = page.waitForRequest(trendingRequest('day'));
    await page
      .getByRole('navigation', { name: 'Feeds' })
      .getByRole('link', { name: /^Trending\b/ })
      .click();
    await dayLoaded;

    const story = slotOf(page, 9001);
    await expect(story.getByText('Trending fixture day story')).toBeVisible();
    await expect(story.locator('.words')).toHaveText('7 sources');
    if (layout === 'magazine') {
      const toggle = story.locator('app-more-sources .toggle');
      await expect(toggle).toHaveText(/6 more/);
      await expect(story.locator('.mini')).toHaveCount(0);
      await toggle.click();
      await expect(story.locator('.mini')).toHaveCount(6);
    } else {
      await expect(story.locator('.also-foot .lead')).toHaveText('Also covered by');
      await expect(story.locator('.also-entry')).toHaveCount(4);
      await story.locator('.also-more').click();
      await expect(story.locator('.also-entry')).toHaveCount(6);
    }
    expect(new URL(page.url()).searchParams.get('entry')).toBeNull();

    const opened = slotOf(page, 9011);
    await expect(opened.locator('.dot')).not.toHaveClass(/\bon\b/);
    await expect(story.locator('.dot')).toHaveClass(/\bon\b/);

    const header = page.locator('app-list-header').first();
    await expect(header.locator('.unread-switch')).toHaveCount(0);
    await expect(header.locator('.mark-all')).toHaveCount(0);

    const hidden = page.waitForRequest(hideRequest);
    await opened.hover();
    await opened.getByRole('button', { name: 'Hide story', exact: true }).click();
    expect((await hidden).postDataJSON()).toEqual({ storyId: 502 });
    await expect(opened).toHaveClass(/\bleaving\b/);
    await expect(story.getByText('Trending fixture day story')).toBeVisible();

    const unhidden = page.waitForRequest(unhideRequest);
    await page
      .locator('app-hidden-story-placeholder')
      .getByRole('button', { name: 'Undo', exact: true })
      .click();
    await unhidden;
    await expect(page.locator('app-hidden-story-placeholder')).toHaveCount(0);
    await expect(opened).not.toHaveClass(/\bleaving\b/);
    await expect(opened).toBeVisible();

    const weekLoaded = page.waitForRequest(trendingRequest('week'));
    await header.getByRole('link', { name: '7 days' }).click();
    await weekLoaded;
    await expect(page.getByText('Trending fixture week story')).toBeVisible();
    expect(new URL(page.url()).searchParams.get('window')).toBe('week');
    await expect(header.getByRole('link', { name: '7 days' })).toHaveAttribute(
      'aria-current',
      'true',
    );
    await expect(header.getByRole('link', { name: '24 h' })).not.toHaveAttribute('aria-current');
  });
}
