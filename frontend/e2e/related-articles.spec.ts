import { test, expect, Locator, Page } from '@playwright/test';
import type { EntryDto } from '../src/app/reader/models';
import type { ReadingLayout } from '../src/app/reader/reading-layout.service';
import { nextFrames, settleAnimations } from './support/animations';
import { signInWithLayout, stubMePreferences } from './support/auth';
import { INLINE_IMAGE } from './support/images';
import { entryDetailJson, entryWire, readerFailedJson, stubEntryStates } from './support/reader';
import { liftTouch, touchDrag } from './support/scroll';

const PHONE = { width: 375, height: 667 };
const DESKTOP = { width: 1280, height: 900 };
const SHOTS = process.env['SHOTS'] === '1';
const SHOTS_DIR = '/private/tmp/claude-501/s/616757905927/scratchpad/shots';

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

function withImage(entry: EntryDto): EntryDto {
  return { ...entry, imageUrl: INLINE_IMAGE, imageWidth: 1200, imageHeight: 800 };
}

const ARTICLE_A = withImage(storyEntry(9101, 'Harbour bridge reopens after repairs', 'Heise'));
const ARTICLE_B = storyEntry(9102, 'Commuters return to the harbour bridge', 'Tagesschau');
const ARTICLE_C = withImage(
  storyEntry(9103, 'What the bridge repairs cost the city', 'Der Spiegel'),
);
const ARTICLES = [ARTICLE_A, ARTICLE_B, ARTICLE_C];

/** Long enough that the article's end, and so the related section, starts below the fold. */
const LONG_BODY = Array.from(
  { length: 24 },
  (_, index) =>
    `<p>Paragraph ${index + 1} of the fixture article, long enough to wrap over several lines on a phone.</p>`,
).join('');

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
      (route) =>
        route.fulfill({
          json: { entries: members > 0 ? others : [], nextCursor: null, memberCount: members },
        }),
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

function relatedSection(page: Page): Locator {
  return page.locator(`${LAYER} app-related-articles section`);
}

async function shot(page: Page, name: string): Promise<void> {
  if (!SHOTS) return;
  await settleAnimations(page.locator('body'));
  await page.screenshot({ path: `${SHOTS_DIR}/${name}.png` });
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
    test.use({ viewport: DESKTOP, deviceScaleFactor: SHOTS ? 2 : 1 });

    test('the meta link expands the collapsed section and scrolls it to the top', async ({
      page,
    }) => {
      await openArticleA(page);
      await expect(relatedLink(page)).toHaveText('Related articles (2)');
      await expect(relatedToggle(page)).toContainText('Related articles');
      await expect(relatedToggle(page)).toContainText('· 2');
      await shot(page, 'desktop-collapsed');
      await relatedToggle(page).scrollIntoViewIfNeeded();
      await shot(page, 'desktop-collapsed-section');
      await page.locator(`${LAYER} h1.title`).scrollIntoViewIfNeeded();

      await jumpToRelated(page);
      await expect(page.locator(`${LAYER} app-related-articles .blocks`)).not.toHaveClass(/airy/);
      await shot(page, 'desktop-expanded-boxed');
    });

    test('the expanded section follows the airy magazine style', async ({ page }) => {
      await openArticleA(page, { magazineStyle: 'airy' });

      await jumpToRelated(page);

      await expect(page.locator(`${LAYER} app-related-articles .blocks`)).toHaveClass(/airy/);
      await shot(page, 'desktop-expanded-airy');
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
    test.use({
      viewport: PHONE,
      hasTouch: true,
      isMobile: true,
      deviceScaleFactor: SHOTS ? 2 : 1,
    });

    test('the meta link expands the collapsed section and scrolls it to the top', async ({
      page,
    }) => {
      await openArticleA(page);
      await expect(relatedLink(page)).toHaveText('Related articles (2)');
      await shot(page, 'phone-collapsed');
      await relatedToggle(page).scrollIntoViewIfNeeded();
      await shot(page, 'phone-collapsed-section');
      await page.locator(`${LAYER} h1.title`).scrollIntoViewIfNeeded();

      await jumpToRelated(page);
      await shot(page, 'phone-after-link-jump');
      await page
        .locator(`${LAYER} app-related-articles .blocks`)
        .evaluate((blocks) => blocks.scrollIntoView({ block: 'end', behavior: 'instant' }));
      await shot(page, 'phone-expanded');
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

      await page.locator(`${LAYER} .bar .close`).click();
      await expectArticle(page, ARTICLE_B);

      await touchDrag(page, `${LAYER} .reader`, { x: 20, y: 400 }, { x: 260, y: 410 });
      await liftTouch(page, `${LAYER} .reader`);
      await expectArticle(page, ARTICLE_A);

      await page.locator(`${LAYER} .bar .close`).click();
      await expect(page.locator('.article-overlay')).toHaveCount(0);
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
