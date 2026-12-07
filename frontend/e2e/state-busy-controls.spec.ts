import { expect, test } from '@playwright/test';
import { nextFrames } from './support/animations';
import { presetLocalStorage } from './support/auth';
import { entryWire, stubOneFeedReader } from './support/reader';

/**
 * #2779: a row's per-user controls are disabled and busy until its state lands, and a click on
 * the icon inside one never opens the article. Every read is stubbed; the state answer is held.
 */
test.use({ viewport: { width: 1280, height: 800 } });

const ENTRY = entryWire({ id: 1, title: 'A row waiting for its state', social: null });

test('a busy favorite swallows an icon click, then enables when the state lands', async ({
  page,
}) => {
  await stubOneFeedReader(page, 'Fixture feed');
  await page.route(
    (url) => url.pathname === '/api/entries',
    (route) => route.fulfill({ json: { entries: [ENTRY], nextCursor: null } }),
  );
  let releaseState!: () => void;
  const stateHeld = new Promise<void>((resolve) => (releaseState = resolve));
  await page.route(
    (url) => url.pathname === '/api/entries/state',
    async (route) => {
      await stateHeld;
      await route.fulfill({
        json: {
          states: [
            {
              id: 1,
              isFavorite: true,
              isKept: false,
              isLiked: false,
              isShared: false,
              savedSearches: [],
              labels: [],
              social: null,
              myVote: null,
              score: null,
              likeCount: null,
              commentCount: null,
            },
          ],
        },
      });
    },
  );
  await presetLocalStorage(page, { 'sfr.layout': 'list' });
  await page.goto('/?subscription=1');

  const favorite = page.locator('app-entry-actions').getByRole('button', { name: 'Favorite' });
  await expect(favorite).toBeDisabled();
  await expect(favorite).toHaveAttribute('aria-busy', 'true');

  const url = page.url();
  const icon = favorite.locator('app-icon');
  await expect(icon).toHaveCSS('pointer-events', 'none');
  const box = (await icon.boundingBox())!;
  await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
  for (let frame = 0; frame < 15; frame++) await nextFrames(page);
  await expect(page.locator('app-reader-view')).toHaveCount(0);
  expect(page.url()).toBe(url);

  releaseState();
  await expect(favorite).toBeEnabled();
  await expect(favorite).toHaveAttribute('aria-pressed', 'true');
  await expect(favorite).not.toHaveAttribute('aria-busy', 'true');
});
