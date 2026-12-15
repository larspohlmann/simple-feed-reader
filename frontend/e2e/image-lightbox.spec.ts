import { test, expect, Page } from '@playwright/test';
import { signInWithLayout } from './support/auth';
import { sizedSvg } from './support/images';
import { entryWire, stubOneArticle } from './support/reader';

const DESKTOP = { width: 1280, height: 800 };
const TITLE = 'Entry with pictures';
const IMAGE_HOST = 'https://images.example.invalid';

const BODY = [
  `<figure><img alt="" src="${IMAGE_HOST}/first.svg" data-srcset="${IMAGE_HOST}/first-2400.svg 2400w"><figcaption>First caption</figcaption></figure>`,
  '<p>Text</p>',
  `<img alt="" title="Second title" src="${IMAGE_HOST}/second.svg">`,
  `<p><img alt="" src="${IMAGE_HOST}/icon.svg"></p>`,
].join('');

const entry = entryWire({
  id: 1,
  title: TITLE,
  url: 'https://example.invalid/1',
  summary: 'summary',
  excerpt: 'summary',
  publishedAt: '2026-07-25T10:00:00Z',
  createdAt: '2026-07-25T10:00:00Z',
  subscriptionId: 5,
  source: 'stub',
});

async function stubImages(page: Page): Promise<void> {
  const images: Record<string, string> = {
    'first.svg': sizedSvg('red', 1200, 600),
    'first-2400.svg': sizedSvg('red', 2400, 1200),
    'second.svg': sizedSvg('blue', 1200, 600),
    'icon.svg': sizedSvg('green', 40, 40),
    'post.svg': sizedSvg('orange', 1200, 800),
  };
  await page.route(`${IMAGE_HOST}/**`, (route) => {
    const name = new URL(route.request().url()).pathname.slice(1);
    return route.fulfill({
      contentType: 'image/svg+xml',
      body: images[name] ?? images['icon.svg'],
    });
  });
}

async function openArticle(page: Page, body = BODY) {
  await stubImages(page);
  await stubOneArticle(page, entry, body);
  await page.reload();
  await page.getByText(TITLE, { exact: false }).first().click();
  const pane = page.locator('app-reader-view');
  await expect(pane.locator('.content p').first()).toBeVisible();
  const pictures = pane.locator('.content img.lightbox-picture');
  await expect(pictures).toHaveCount(2);
  return pictures;
}

async function currentPictureBox(page: Page): Promise<{ y: number; height: number }> {
  return page.locator('.app-lightbox .pswp__img').evaluateAll((images) => {
    const middle = window.innerWidth / 2;
    const rects = images.map((image) => image.getBoundingClientRect());
    const current = rects.find((rect) => rect.left <= middle && rect.right >= middle);
    return { y: current?.top ?? NaN, height: current?.height ?? NaN };
  });
}

async function distanceFromViewportMiddle(page: Page): Promise<number> {
  const picture = await currentPictureBox(page);
  return Math.abs(picture.y + picture.height / 2 - DESKTOP.height / 2);
}

test.describe('Image lightbox', () => {
  test.use({ viewport: DESKTOP });

  test('opens a picture with its caption below it', async ({ page }) => {
    expect(await signInWithLayout(page, 'list')).toBe(true);
    const pictures = await openArticle(page);
    await pictures.first().click();

    const lightbox = page.locator('.app-lightbox');
    await expect(lightbox).toBeVisible();
    await expect(lightbox.locator('.app-lightbox-position')).toHaveText('1 / 2');
    const caption = lightbox.locator('.app-lightbox-caption');
    await expect(caption).toHaveText('First caption');

    const imageBox = await currentPictureBox(page);
    const captionBox = await caption.boundingBox();
    expect(captionBox!.y).toBeGreaterThanOrEqual(imageBox.y + imageBox.height - 1);
  });

  test('keeps pictures and arrows at one height, however long the caption', async ({ page }) => {
    expect(await signInWithLayout(page, 'list')).toBe(true);
    const longCaption = 'A caption long enough to wrap over several lines. '.repeat(8);
    const pictures = await openArticle(page, BODY.replace('First caption', longCaption));
    await pictures.first().click();

    const lightbox = page.locator('.app-lightbox');
    const caption = lightbox.locator('.app-lightbox-caption');
    const next = lightbox.locator('.pswp__button--arrow--next');
    await expect.poll(() => distanceFromViewportMiddle(page)).toBeLessThanOrEqual(1);
    const longCaptionBox = (await caption.boundingBox())!;
    const pictureBox = await currentPictureBox(page);
    expect(longCaptionBox.height).toBeGreaterThan(60);
    expect(longCaptionBox.y).toBeGreaterThanOrEqual(pictureBox.y + pictureBox.height - 1);
    const nextBox = (await next.boundingBox())!;

    await next.click();
    await expect(caption).toHaveText('Second title');
    await expect.poll(() => distanceFromViewportMiddle(page)).toBeLessThanOrEqual(1);
    const previousBox = (await lightbox.locator('.pswp__button--arrow--prev').boundingBox())!;
    expect(previousBox.y).toBe(nextBox.y);
    expect(nextBox.y + nextBox.height / 2).toBeCloseTo(DESKTOP.height / 2, 0);
  });

  test('scrolls a very long caption below the picture, cut at a whole line', async ({ page }) => {
    expect(await signInWithLayout(page, 'list')).toBe(true);
    const endlessCaption = 'A caption that goes on and on and on. '.repeat(60);
    const pictures = await openArticle(page, BODY.replace('First caption', endlessCaption));
    await pictures.first().click();

    const caption = page.locator('.app-lightbox .app-lightbox-caption');
    await expect(caption).toHaveClass(/more-below/);
    await expect.poll(() => distanceFromViewportMiddle(page)).toBeLessThanOrEqual(1);
    const pictureBox = await currentPictureBox(page);
    const captionBox = (await caption.boundingBox())!;
    expect(captionBox.y).toBeGreaterThanOrEqual(pictureBox.y + pictureBox.height - 1);
    expect(captionBox.y + captionBox.height).toBeLessThanOrEqual(DESKTOP.height);
    const shownLines = await caption.evaluate(
      (element) => element.clientHeight / parseFloat(getComputedStyle(element).lineHeight),
    );
    expect(shownLines).toBeGreaterThanOrEqual(2);
    expect(shownLines).toBeCloseTo(Math.round(shownLines), 1);
  });

  test('opens a body picture at the versions its data-srcset lists', async ({ page }) => {
    expect(await signInWithLayout(page, 'list')).toBe(true);
    const pictures = await openArticle(page);
    await expect(pictures.first()).toHaveAttribute('data-srcset', /first-2400\.svg 2400w/);
    await pictures.first().click();

    const current = page.locator(
      '.app-lightbox .pswp__item[aria-hidden="false"] .pswp__img:not(.pswp__img--placeholder)',
    );
    await expect(current).toHaveAttribute('srcset', /first-2400\.svg 2400w/);
  });

  test('steps with next and previous', async ({ page }) => {
    expect(await signInWithLayout(page, 'list')).toBe(true);
    const pictures = await openArticle(page);
    await pictures.first().click();

    const lightbox = page.locator('.app-lightbox');
    const position = lightbox.locator('.app-lightbox-position');
    await expect(position).toHaveText('1 / 2');
    await lightbox.locator('.pswp__button--arrow--next').click();
    await expect(position).toHaveText('2 / 2');
    await expect(lightbox.locator('.app-lightbox-caption')).toHaveText('Second title');
    await expect(lightbox.locator('.pswp__button--arrow--next')).toHaveAttribute('disabled', '');
    await lightbox.locator('.pswp__button--arrow--prev').click();
    await expect(position).toHaveText('1 / 2');
  });

  test('Escape closes and focus returns to the picture', async ({ page }) => {
    expect(await signInWithLayout(page, 'list')).toBe(true);
    const pictures = await openArticle(page);
    await pictures.first().click();
    await expect(page.locator('.app-lightbox')).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(page.locator('.pswp')).toBeHidden();
    await expect(pictures.first()).toBeFocused();
  });

  test('a post image in the magazine opens the article, not the lightbox', async ({ page }) => {
    expect(await signInWithLayout(page, 'magazine')).toBe(true);
    await stubImages(page);
    const post = entryWire({
      id: 2,
      title: 'Post with a picture',
      url: 'https://example.invalid/2',
      share: 'media',
      media: [{ url: `${IMAGE_HOST}/post.svg`, kind: 'image', width: 1200, height: 800 }],
    });
    await stubOneArticle(page, post, '<p>Post body</p>');
    await page.reload();

    const image = page.locator('app-post-media img').first();
    await expect(image).toBeVisible();
    await image.click();

    await expect(page.locator('app-reader-view')).toBeVisible();
    await expect(page.locator('.pswp, .app-lightbox')).toHaveCount(0);
  });
});
