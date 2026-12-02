import { articleHost } from '../../../../testing/article-host-testing';
import {
  canEnlarge,
  collectArticlePictures,
  isImageFileLink,
  isLightboxPicture,
} from './article-pictures';

const COLUMN = 690;

function loaded(image: HTMLImageElement, naturalWidth = 800): HTMLImageElement {
  Object.defineProperty(image, 'complete', { value: true });
  Object.defineProperty(image, 'naturalWidth', { value: naturalWidth });
  return image;
}

function firstImage(html: string): HTMLImageElement {
  return articleHost(html).querySelector('img')!;
}

function anchor(href: string): HTMLAnchorElement {
  const link = document.createElement('a');
  link.setAttribute('href', href);
  return link;
}

describe('article pictures', () => {
  it('picks a loaded picture marked to fill the column', () => {
    const image = loaded(firstImage('<img class="reader-fill" src="https://x.test/a.jpg">'));

    expect(isLightboxPicture(image, COLUMN)).toBe(true);
  });

  it('skips a loaded picture that stays small', () => {
    const image = loaded(firstImage('<img src="https://x.test/icon.png">'), 32);

    expect(isLightboxPicture(image, COLUMN)).toBe(false);
  });

  it('picks a picture shown small whose versions reach the fill threshold', () => {
    const image = loaded(
      firstImage(
        '<img src="https://x.test/a-300.jpg" data-srcset="https://x.test/a-300.jpg 300w, https://x.test/a-1536.jpg 1536w">',
      ),
      300,
    );

    expect(isLightboxPicture(image, COLUMN)).toBe(true);
  });

  it('skips the same picture without versions', () => {
    const image = loaded(firstImage('<img src="https://x.test/a-300.jpg">'), 300);

    expect(isLightboxPicture(image, COLUMN)).toBe(false);
  });

  it('skips an icon whose versions stay small', () => {
    const image = loaded(
      firstImage(
        '<img src="https://x.test/icon-64.png" data-srcset="https://x.test/icon-64.png 64w, https://x.test/icon-128.png 128w">',
      ),
      64,
    );

    expect(isLightboxPicture(image, COLUMN)).toBe(false);
  });

  it('keeps a picture that has not loaded yet', () => {
    const image = firstImage('<img src="https://x.test/a.jpg">');
    Object.defineProperty(image, 'complete', { value: false });

    expect(isLightboxPicture(image, COLUMN)).toBe(true);
  });

  it('skips a broken picture', () => {
    const image = loaded(firstImage('<img class="reader-fill" src="https://x.test/a.jpg">'), 0);

    expect(isLightboxPicture(image, COLUMN)).toBe(false);
  });

  it('skips a broken slideshow slide', () => {
    const image = firstImage(
      '<figure class="reader-slideshow"><ol><li><img src="https://x.test/1.jpg"></li></ol></figure>',
    );

    expect(isLightboxPicture(loaded(image, 0), COLUMN)).toBe(false);
  });

  it('picks every slideshow slide, filled or not', () => {
    const host = articleHost(
      '<figure class="reader-slideshow"><ol>' +
        '<li><img class="reader-fill" src="https://x.test/1.jpg"></li>' +
        '<li><img src="https://x.test/2.jpg"></li></ol></figure>',
    );
    const slides = Array.from(host.querySelectorAll('img')).map((image) => loaded(image));

    expect(slides.map((slide) => isLightboxPicture(slide, COLUMN))).toEqual([true, true]);
  });

  it('skips a picture that links to a page', () => {
    const image = firstImage(
      '<a href="https://x.test/story"><img class="reader-fill" src="https://x.test/a.jpg"></a>',
    );

    expect(isLightboxPicture(image, COLUMN)).toBe(false);
  });

  it('takes a picture linked to its image file', () => {
    const image = firstImage(
      '<a href="https://x.test/big.JPG?w=2"><img class="reader-fill" src="https://x.test/a.jpg"></a>',
    );

    expect(isLightboxPicture(loaded(image), COLUMN)).toBe(true);
  });

  it('skips a picture inside an island', () => {
    const image = firstImage(
      '<div class="reader-island"><img class="reader-fill" src="https://x.test/a.jpg"></div>',
    );

    expect(isLightboxPicture(image, COLUMN)).toBe(false);
  });

  it('skips an image without a src', () => {
    expect(canEnlarge(firstImage('<img class="reader-fill" alt="x">'))).toBe(false);
  });

  it('skips an inline data image, which the lightbox cannot open', () => {
    expect(
      canEnlarge(firstImage('<img class="reader-fill" src="data:image/png;base64,AAAA">')),
    ).toBe(false);
  });

  it('takes an image the proxy swapped to its own bytes', () => {
    expect(canEnlarge(firstImage(`<img src="blob:${location.origin}/7f3">`))).toBe(true);
  });

  it('collects in document order', () => {
    const host = articleHost(
      '<p><img class="reader-fill" src="https://x.test/1.jpg"></p>' +
        '<img src="https://x.test/icon.png">' +
        '<figure><img class="reader-fill" src="https://x.test/2.jpg"></figure>' +
        '<figure class="reader-slideshow"><ol><li><img src="https://x.test/3.jpg"></li></ol></figure>',
    );
    const widths = [800, 32, 800, 800];
    host.querySelectorAll('img').forEach((image, index) => loaded(image, widths[index]));

    expect(collectArticlePictures(host).map((image) => image.getAttribute('src'))).toEqual([
      'https://x.test/1.jpg',
      'https://x.test/2.jpg',
      'https://x.test/3.jpg',
    ]);
  });

  describe('isImageFileLink', () => {
    it.each([
      'https://x.test/a.jpg',
      'https://x.test/a.jpeg#zoom',
      'https://x.test/a.PNG',
      'http://x.test/a.webp?size=full',
      'https://x.test/a.avif',
      'https://x.test/a.gif',
    ])('takes %s as an image file', (href) => {
      expect(isImageFileLink(anchor(href))).toBe(true);
    });

    it.each([
      'https://x.test/story',
      'https://x.test/story?file=a.jpg',
      'https://x.test/a.svg',
      'javascript:alert(1)//a.jpg',
      'data:image/png;base64,a.png',
      'https://[bad/a.jpg',
    ])('takes %s as a page', (href) => {
      expect(isImageFileLink(anchor(href))).toBe(false);
    });
  });
});
