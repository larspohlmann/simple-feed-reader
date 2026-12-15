import { test, expect, Locator, Page, Route } from '@playwright/test';
import { aLinkCard } from '../src/testing/entry-testing';
import type { EntryDto } from '../src/app/reader/models';
import type { ReadingLayout } from '../src/app/reader/reading-layout.service';
import { nextFrames, settleAnimations } from './support/animations';
import { signInWithLayout, stubMePreferences } from './support/auth';
import { withInlineImage } from './support/images';
import { entryDetailJson, entryWire, readerFailedJson, stubEntryStates } from './support/reader';
import { liftTouch, touchDrag } from './support/scroll';

const PHONE = { width: 375, height: 667 };
const DESKTOP = { width: 1280, height: 900 };

const STORY_ID = 12;

const LAYER = 'app-reader-view app-article-layer';

function storyEntry(id: number, title: string, source: string): EntryDto {
  return entryWire({
    id,
    title,
    url: `https://fixtures.invalid/related/${id}`,
    summary: `${title}: a summary long enough that the planner has a dek to place.`,
    excerpt: `${title}: a summary long enough that the planner has a dek to place.`,
    source,
    subscriptionId: id,
  });
}

const ARTICLE_A = withInlineImage(
  storyEntry(9101, 'Harbour bridge reopens after repairs', 'Heise'),
);
const ARTICLE_B = storyEntry(9102, 'Commuters return to the harbour bridge', 'Tagesschau');
const ARTICLE_C = withInlineImage(
  storyEntry(9103, 'What the bridge repairs cost the city', 'Der Spiegel'),
);
const ARTICLES = [ARTICLE_A, ARTICLE_B, ARTICLE_C];

const LINK_CARD = aLinkCard({ title: 'The harbour bridge story' });
const LINK_POST = entryWire({
  id: 9104,
  title: 'A post sharing the bridge story',
  subscriptionId: 9104,
  source: 'Fixture feed',
  share: 'link',
  linkCards: [LINK_CARD],
});
const LINKED_PAGE = {
  status: 'ok',
  url: LINK_CARD.url,
  title: LINK_CARD.title,
  byline: null,
  siteName: 'news.test',
  contentHtml: '<p>The linked bridge story</p>',
  excerpt: null,
  paywalled: false,
  originalHero: null,
  extractedAt: '2026-08-01T12:50:34+00:00',
};

/** Long enough that the article's end, and so the related section, starts below the fold. */
const LONG_BODY = Array.from(
  { length: 24 },
  (_, index) =>
    `<p>Paragraph ${index + 1} of the fixture article, long enough to wrap over several lines on a phone.</p>`,
).join('');

/** A story-related answer cut to the request's `limit`, as the API cuts it: 1 for a collapsed section's count. */
function fulfilRelated(route: Route, entries: EntryDto[], memberCount: number): Promise<void> {
  const limit = Number(new URL(route.request().url()).searchParams.get('limit'));
  return route.fulfill({
    json: {
      entries: entries.slice(0, limit),
      nextCursor: entries.length > limit ? 'more' : null,
      memberCount,
      story: memberCount > 0 ? { id: STORY_ID, followed: false } : null,
    },
  });
}

/** Each article's story holds the other two; `memberCount` 0 answers an article in no story. */
async function stubArticles(page: Page, memberCount: (entry: EntryDto) => number): Promise<void> {
  await stubEntryStates(page, ARTICLES);
  await page.route('**/api/entries/mark-read-batch', (route) => route.fulfill({ status: 204 }));
  await page.route('**/api/entries/*/reader', (route) =>
    route.fulfill({ json: readerFailedJson('unextractable') }),
  );
  await page.route(
    (url) => /^\/api\/entries\/\d+\/state$/.test(url.pathname),
    (route) => route.fulfill({ json: { state: {} } }),
  );
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      return route.fulfill({ json: { entries: [ARTICLE_A], nextCursor: null } });
    },
  );
  for (const article of ARTICLES) {
    await page.route(
      (url) => url.pathname === `/api/entries/${article.id}`,
      (route) => {
        if (route.request().method() !== 'GET') return route.fallback();
        return route.fulfill({ json: entryDetailJson(article, LONG_BODY) });
      },
    );
    const others = ARTICLES.filter((other) => other.id !== article.id).reverse();
    const members = memberCount(article);
    await page.route(
      (url) => url.pathname === `/api/entries/${article.id}/story-related`,
      (route) => fulfilRelated(route, members > 0 ? others : [], members),
    );
  }
}

interface ReaderOptions {
  layout?: ReadingLayout;
  magazineStyle?: 'boxed' | 'airy';
  memberCount?: (entry: EntryDto) => number;
}

async function openArticleA(page: Page, options: ReaderOptions = {}): Promise<void> {
  const { layout = 'magazine', magazineStyle = 'boxed', memberCount = () => 2 } = options;
  test.skip(!(await signInWithLayout(page, layout)), 'seeded admin login unavailable');
  await stubMePreferences(page, () => ({ trendingEnabled: true, magazineStyle }));
  await stubArticles(page, memberCount);
  await page.reload();
  await page.getByText(ARTICLE_A.title, { exact: true }).first().click();
  await expectArticle(page, ARTICLE_A);
}

/** The list holds a post sharing a link; its card opens the link reader, whose story holds articles B and C. */
async function openLinkReader(page: Page): Promise<Locator> {
  test.skip(!(await signInWithLayout(page, 'magazine')), 'seeded admin login unavailable');
  await stubMePreferences(page, () => ({ trendingEnabled: true }));
  await stubArticles(page, () => 2);
  await stubEntryStates(page, [...ARTICLES, LINK_POST]);
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      return route.fulfill({ json: { entries: [LINK_POST], nextCursor: null } });
    },
  );
  await page.route(/\/api\/reader\?/, (route) => route.fulfill({ json: LINKED_PAGE }));
  await page.route(
    (url) => url.pathname === '/api/entries/story-related' && url.searchParams.has('url'),
    (route) => fulfilRelated(route, [ARTICLE_C, ARTICLE_B], 2),
  );
  await page.reload();
  await page.locator('app-link-card button.open-in-reader').first().click();
  const linkReader = page.locator('app-link-reader');
  await expect(linkReader).toContainText('The linked bridge story');
  return linkReader;
}

/** The open article is `entry`, in place: its layer is not mid-slide or off-screen. */
async function expectArticle(page: Page, entry: EntryDto): Promise<void> {
  await expect(page.locator(`${LAYER} h1.title`)).toHaveText(entry.title);
  await settleAnimations(page.locator('.main'));
  await expect(page.locator(`${LAYER} .frame`)).toHaveCSS('transform', 'none');
  const frame = (await page.locator(`${LAYER} .frame`).boundingBox())!;
  const viewportWidth = page.viewportSize()!.width;
  expect(frame.x).toBeGreaterThanOrEqual(0);
  expect(frame.x + frame.width).toBeLessThanOrEqual(viewportWidth + 1);
}

function relatedLink(page: Page): Locator {
  return page.locator(`${LAYER} a.related-link`);
}

function relatedToggle(page: Page): Locator {
  return page.locator(`${LAYER} button.related-toggle`);
}

function relatedBlocks(page: Page): Locator {
  return page.locator(`${LAYER} app-related-articles app-magazine-block`);
}

async function expandRelated(page: Page): Promise<void> {
  await relatedToggle(page).scrollIntoViewIfNeeded();
  await relatedToggle(page).click();
  await expect(relatedToggle(page)).toHaveAttribute('aria-expanded', 'true');
  await expect(relatedBlocks(page).first()).toBeVisible();
}

async function openRelatedCard(page: Page, entry: EntryDto): Promise<void> {
  await page
    .locator(`${LAYER} app-related-articles`)
    .getByText(entry.title, { exact: true })
    .first()
    .click();
  await expectArticle(page, entry);
}

/** The reading pane's top: below the article's toolbar, or below its nameplate strip once the toolbar retracts. */
function readingPaneTop(page: Page): Promise<number> {
  return page.locator(LAYER).evaluate((layer) => {
    const bar = layer.querySelector('.bar');
    const chrome = bar && !bar.classList.contains('hidden') ? bar : layer.querySelector('.mini');
    return Math.max(0, chrome?.getBoundingClientRect().bottom ?? 0);
  });
}

/** The related section's card for `entry`. */
function relatedCard(page: Page, entry: EntryDto): Locator {
  return page
    .locator(`${LAYER} app-related-articles`)
    .locator(
      ':is(app-entry-compact, app-entry-hero, app-entry-split, app-entry-thumb, app-entry-wide, app-entry-kicker, app-entry-media)',
    )
    .filter({ hasText: entry.title });
}

function storyBell(page: Page): Locator {
  return page.locator(`${LAYER} app-related-story-follow button`);
}

function relatedSection(page: Page): Locator {
  return page.locator(`${LAYER} app-related-articles section`);
}

async function jumpToRelated(page: Page): Promise<void> {
  await expect(relatedToggle(page)).toHaveAttribute('aria-expanded', 'false');
  await expect(relatedBlocks(page)).toHaveCount(0);

  await relatedLink(page).click();

  await expect(relatedToggle(page)).toHaveAttribute('aria-expanded', 'true');
  await expect(relatedBlocks(page).first()).toBeVisible();
  const gap = async () =>
    (await relatedSection(page).boundingBox())!.y - (await readingPaneTop(page));
  await expect
    .poll(gap, { message: 'the section lands at the top of the reading pane' })
    .toBeLessThan(40);
  expect(await gap()).toBeGreaterThanOrEqual(0);
}

test.describe('Related articles (#2919)', () => {
  test.describe('desktop', () => {
    test.use({ viewport: DESKTOP });

    test('the meta link expands the collapsed section and scrolls it to the top', async ({
      page,
    }) => {
      await openArticleA(page);
      await expect(relatedLink(page)).toHaveText('Related articles (2)');
      await expect(relatedToggle(page)).toContainText('Related articles');
      await expect(relatedToggle(page)).toContainText('· 2');

      await jumpToRelated(page);
      await expect(page.locator(`${LAYER} app-related-articles .blocks`)).not.toHaveClass(/airy/);
    });

    test('the expanded section follows the airy magazine style', async ({ page }) => {
      await openArticleA(page, { magazineStyle: 'airy' });

      await jumpToRelated(page);

      await expect(page.locator(`${LAYER} app-related-articles .blocks`)).toHaveClass(/airy/);
    });

    test('a related jump from the link reader steps back to the link', async ({ page }) => {
      const linkReader = await openLinkReader(page);
      const linkParam = new URL(page.url()).searchParams.get('link');
      expect(linkParam).not.toBeNull();
      await linkReader.locator('a.related-link').click();
      await expect(linkReader.locator('button.related-toggle')).toHaveAttribute(
        'aria-expanded',
        'true',
      );

      await linkReader
        .locator('app-related-articles')
        .getByText(ARTICLE_B.title, { exact: true })
        .first()
        .click();
      await expectArticle(page, ARTICLE_B);
      await expect(linkReader).toHaveCount(0);

      await page
        .locator(`${LAYER} .bar`)
        .getByRole('button', { name: 'Back to article', exact: true })
        .click();

      await expect(linkReader).toContainText('The linked bridge story');
      await expect.poll(() => new URL(page.url()).searchParams.get('link')).toBe(linkParam);
      expect(new URL(page.url()).searchParams.get('entry')).toBeNull();
    });

    test('the bell follows the story and the section stays as it was', async ({ page }) => {
      await openArticleA(page);
      await page.route(
        (url) => url.pathname === `/api/trending/stories/${STORY_ID}/follow`,
        (route) => route.fulfill({ status: 204 }),
      );
      await page.route(
        (url) => url.pathname === '/api/trending/followed',
        (route) =>
          route.fulfill({
            json: {
              stories: [
                {
                  id: STORY_ID,
                  headline: 'The harbour bridge story',
                  newCount: 0,
                  quiet: false,
                  lastJoinedAt: '2026-08-01T12:00:00+00:00',
                },
              ],
              nextBuildDueAt: null,
            },
          }),
      );
      await storyBell(page).scrollIntoViewIfNeeded();
      await expect(storyBell(page)).toHaveAccessibleName('Follow story');

      await storyBell(page).click();

      await expect(storyBell(page)).toHaveAccessibleName('Unfollow story');
      await expect(relatedToggle(page)).toHaveAttribute('aria-expanded', 'false');
    });

    test('a related card flips its star as it saves, and puts it back when the save fails', async ({
      page,
    }) => {
      await openArticleA(page);
      await expandRelated(page);
      const star = relatedCard(page, ARTICLE_B).getByRole('button', {
        name: 'Favorite',
        exact: true,
      });
      await expect(star).toHaveAttribute('aria-pressed', 'false');

      await star.click();
      await expect(star).toHaveAttribute('aria-pressed', 'true');

      let failSave: () => void = () => undefined;
      const saveHeld = new Promise<void>((resolve) => (failSave = resolve));
      await page.route(`**/api/entries/${ARTICLE_B.id}/state`, async (route) => {
        await saveHeld;
        await route.fulfill({ status: 500, json: { title: 'Fixture failure' } });
      });
      await star.click();
      await expect(star).toHaveAttribute('aria-pressed', 'false');
      failSave();
      await expect(star).toHaveAttribute('aria-pressed', 'true');
    });

    test('a sidebar button mid-chain opens the sidebar and keeps the article', async ({ page }) => {
      await openArticleA(page, { layout: 'pane' });
      await page.getByRole('button', { name: 'Hide sidebar' }).click();
      await expect(page.getByRole('navigation', { name: 'Feeds' })).toBeHidden();
      await expandRelated(page);
      await openRelatedCard(page, ARTICLE_B);

      await page
        .locator('.sidebar-show-slot')
        .getByRole('button', { name: 'Show sidebar' })
        .click();

      await expect(page.getByRole('navigation', { name: 'Feeds' })).toBeVisible();
      await expectArticle(page, ARTICLE_B);
      await expect(page).toHaveURL(new RegExp(`entry=${ARTICLE_B.id}`));
    });
  });

  test.describe('phone', () => {
    test.use({ viewport: PHONE, hasTouch: true, isMobile: true });

    test('the meta link expands the collapsed section and scrolls it to the top', async ({
      page,
    }) => {
      await openArticleA(page);
      await expect(relatedLink(page)).toHaveText('Related articles (2)');

      await jumpToRelated(page);
    });

    test('back steps through the chain of related jumps, then returns to the list', async ({
      page,
    }) => {
      await openArticleA(page);
      await expandRelated(page);
      await openRelatedCard(page, ARTICLE_B);
      await expect(relatedToggle(page)).toHaveAttribute('aria-expanded', 'false');
      await expandRelated(page);
      await openRelatedCard(page, ARTICLE_C);
      await expect(page.locator(`${LAYER} .bar .close`)).toHaveAttribute(
        'aria-label',
        'Back to article',
      );

      await page.locator(`${LAYER} .bar .close`).click();
      await expectArticle(page, ARTICLE_B);

      await touchDrag(page, `${LAYER} .reader`, { x: 20, y: 400 }, { x: 260, y: 410 });
      await liftTouch(page, `${LAYER} .reader`);
      await expectArticle(page, ARTICLE_A);
      await expect(page.locator(`${LAYER} .bar .close`)).toHaveAttribute(
        'aria-label',
        'Back to list',
      );

      await page.locator(`${LAYER} .bar .close`).click();
      await expect(page.locator('.article-overlay')).toHaveCount(0);
    });

    test('the bell shows as a 44px icon without its label', async ({ page }) => {
      await page.setViewportSize({ width: 390, height: 844 });
      await openArticleA(page);
      await storyBell(page).scrollIntoViewIfNeeded();

      await expect(storyBell(page).locator('.txt')).toBeHidden();
      await expect(storyBell(page)).toHaveAccessibleName('Follow story');
      const box = (await storyBell(page).boundingBox())!;
      expect(box.width).toBeGreaterThanOrEqual(44);
      expect(box.height).toBeGreaterThanOrEqual(44);
    });

    test('an article in no story shows neither the link nor the section', async ({ page }) => {
      const answered = page.waitForResponse((response) =>
        response.url().includes(`/api/entries/${ARTICLE_A.id}/story-related`),
      );
      await openArticleA(page, { memberCount: () => 0 });
      await answered;
      await nextFrames(page);

      await expect(relatedLink(page)).toHaveCount(0);
      await expect(relatedSection(page)).toHaveCount(0);
    });
  });
});
