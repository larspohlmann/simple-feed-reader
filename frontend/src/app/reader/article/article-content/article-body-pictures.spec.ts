import { TestBed } from '@angular/core/testing';
import { attachedArticleHost } from '../../../../testing/article-host-testing';
import { ImageLightbox } from '../../../shared/lightbox/image-lightbox.service';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { ArticleBodyPictures } from './article-body-pictures';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

const PICTURE = '<img class="reader-fill" src="https://x.test/a.jpg">';

function loaded(image: HTMLImageElement, naturalWidth = 800): HTMLImageElement {
  Object.defineProperty(image, 'complete', { configurable: true, value: true });
  Object.defineProperty(image, 'naturalWidth', { configurable: true, value: naturalWidth });
  return image;
}

function unloaded(image: HTMLImageElement): HTMLImageElement {
  Object.defineProperty(image, 'complete', { configurable: true, value: false });
  return image;
}

function click(target: Element): MouseEvent {
  const event = new MouseEvent('click', { bubbles: true, cancelable: true });
  target.dispatchEvent(event);
  return event;
}

function press(target: Element, key: string): KeyboardEvent {
  const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
  target.dispatchEvent(event);
  return event;
}

describe('ArticleBodyPictures', () => {
  let lightbox: ArticleLightbox;
  let openArticleAt: jest.SpyInstance;
  let forgetBody: jest.SpyInstance;
  let pictures: ArticleBodyPictures;

  function mountBody(html: string, prepare: (image: HTMLImageElement) => void = loaded) {
    const host = attachedArticleHost(html);
    host.querySelectorAll('img').forEach((image) => prepare(image));
    pictures.mount(host);
    return host;
  }

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        ArticleLightbox,
        { provide: ImageLightbox, useValue: { open: jest.fn() } },
        { provide: ImageProxyService, useValue: { isRecovered: () => false } },
      ],
    });
    lightbox = TestBed.inject(ArticleLightbox);
    openArticleAt = jest.spyOn(lightbox, 'openArticleAt').mockReturnValue(true);
    forgetBody = jest.spyOn(lightbox, 'forgetBody');
    pictures = new ArticleBodyPictures(lightbox, () => 'Enlarge image');
  });

  afterEach(() => {
    pictures.release();
    document.body.replaceChildren();
  });

  it('marks a picture that fills the column', () => {
    const image = mountBody(PICTURE).querySelector('img')!;

    expect(image.classList).toContain('lightbox-picture');
    expect(image.getAttribute('tabindex')).toBe('0');
    expect(image.getAttribute('role')).toBe('button');
    expect(image.getAttribute('aria-label')).toBe('Enlarge image');
  });

  it('leaves a loaded small picture unmarked', () => {
    const image = mountBody('<img src="https://x.test/icon.png">', (icon) =>
      loaded(icon, 32),
    ).querySelector('img')!;

    expect(image.classList).not.toContain('lightbox-picture');
    expect(image.hasAttribute('tabindex')).toBe(false);
    expect(image.hasAttribute('role')).toBe(false);
    expect(image.hasAttribute('aria-label')).toBe(false);
  });

  it('unmarks a picture that proves small once it loads', () => {
    const image = mountBody('<img src="https://x.test/icon.png">', unloaded).querySelector('img')!;
    expect(image.classList).toContain('lightbox-picture');

    loaded(image, 32).dispatchEvent(new Event('load'));

    expect(image.classList).not.toContain('lightbox-picture');
    expect(image.hasAttribute('tabindex')).toBe(false);
    expect(image.hasAttribute('role')).toBe(false);
    expect(image.hasAttribute('aria-label')).toBe(false);
  });

  it('keeps a picture marked that loads to fill the column', () => {
    const image = mountBody('<img src="https://x.test/a.jpg">', unloaded).querySelector('img')!;

    image.classList.add('reader-fill');
    loaded(image).dispatchEvent(new Event('load'));

    expect(image.classList).toContain('lightbox-picture');
  });

  it("reads the fill that the image's own load listener gives it", () => {
    const image = mountBody('<img src="https://x.test/a.jpg">', (picture) => {
      unloaded(picture);
      picture.addEventListener('load', () => picture.classList.add('reader-fill'), { once: true });
    }).querySelector('img')!;

    loaded(image).dispatchEvent(new Event('load'));

    expect(image.classList).toContain('lightbox-picture');
  });

  it('opens at the clicked picture and cancels the default', () => {
    const image = mountBody(PICTURE).querySelector('img')!;

    const event = click(image);

    expect(event.defaultPrevented).toBe(true);
    expect(openArticleAt).toHaveBeenCalledWith(image);
  });

  it('cancels a link to the image file', () => {
    const image = mountBody(`<a href="https://x.test/a-full.jpg">${PICTURE}</a>`).querySelector(
      'img',
    )!;

    const event = click(image);

    expect(event.defaultPrevented).toBe(true);
    expect(openArticleAt).toHaveBeenCalledWith(image);
  });

  it('takes an image-file link out of the tab order while its picture is marked', () => {
    const host = mountBody(`<a href="https://x.test/a-full.jpg" tabindex="3">${PICTURE}</a>`);
    const link = host.querySelector('a')!;
    expect(link.getAttribute('tabindex')).toBe('-1');

    pictures.release();

    expect(link.getAttribute('tabindex')).toBe('3');
  });

  it('gives the link its tab stop back once its picture proves small', () => {
    const host = mountBody(`<a href="https://x.test/a-full.jpg">${PICTURE}</a>`, unloaded);
    const link = host.querySelector('a')!;
    expect(link.getAttribute('tabindex')).toBe('-1');

    loaded(host.querySelector('img')!, 32).classList.remove('reader-fill');
    host.querySelector('img')!.dispatchEvent(new Event('load'));

    expect(link.hasAttribute('tabindex')).toBe(false);
  });

  it('opens the picture an image-file link wraps when the link is clicked', () => {
    const host = mountBody(`<a href="https://x.test/a-full.jpg">${PICTURE}</a>`);

    const event = click(host.querySelector('a')!);

    expect(event.defaultPrevented).toBe(true);
    expect(openArticleAt).toHaveBeenCalledWith(host.querySelector('img'));
  });

  it('lets a click through when the picture is in no gallery', () => {
    const image = mountBody(`<a href="https://x.test/a-full.jpg">${PICTURE}</a>`).querySelector(
      'img',
    )!;
    openArticleAt.mockReturnValue(false);

    const event = click(image);

    expect(event.defaultPrevented).toBe(false);
  });

  it('unmarks a picture that breaks, and marks it again once it loads', () => {
    const image = mountBody(PICTURE).querySelector('img')!;

    Object.defineProperty(image, 'naturalWidth', { configurable: true, value: 0 });
    image.dispatchEvent(new Event('error'));
    expect(image.classList).not.toContain('lightbox-picture');
    expect(image.hasAttribute('tabindex')).toBe(false);

    loaded(image).dispatchEvent(new Event('load'));
    expect(image.classList).toContain('lightbox-picture');
  });

  it('leaves a picture that links to a page alone', () => {
    const image = mountBody(`<a href="https://x.test/story">${PICTURE}</a>`).querySelector('img')!;

    const event = click(image);

    expect(event.defaultPrevented).toBe(false);
    expect(openArticleAt).not.toHaveBeenCalled();
  });

  it('leaves a click beside the pictures alone', () => {
    const host = mountBody(`<p>Text</p>${PICTURE}`);

    const event = click(host.querySelector('p')!);

    expect(event.defaultPrevented).toBe(false);
    expect(openArticleAt).not.toHaveBeenCalled();
  });

  it('opens on Enter and on Space', () => {
    const image = mountBody(PICTURE).querySelector('img')!;

    const enter = press(image, 'Enter');
    const space = press(image, ' ');

    expect(enter.defaultPrevented).toBe(true);
    expect(space.defaultPrevented).toBe(true);
    expect(openArticleAt).toHaveBeenCalledTimes(2);
  });

  it('ignores other keys', () => {
    const image = mountBody(PICTURE).querySelector('img')!;

    const tab = press(image, 'Tab');

    expect(tab.defaultPrevented).toBe(false);
    expect(openArticleAt).not.toHaveBeenCalled();
  });

  it('stops listening once released', () => {
    const host = mountBody(PICTURE);

    pictures.release();
    const event = click(host.querySelector('img')!);

    expect(event.defaultPrevented).toBe(false);
    expect(openArticleAt).not.toHaveBeenCalled();
    expect(forgetBody).toHaveBeenCalledWith(host);
  });
});
