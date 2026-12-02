import { articleHost } from '../../../../testing/article-host-testing';
import { LightboxCaption } from '../../../shared/lightbox/lightbox-slide';
import { EntryMediumDto } from '../../entry-medium';
import {
  SlideContext,
  bodyPictureSlide,
  leadSlide,
  pictureCaption,
  postMediumSlide,
  widestCandidateWidth,
} from './picture-slide';

const COLUMN: SlideContext = { columnWidth: 700, proxiedBytes: null };

function loaded(image: HTMLImageElement, naturalWidth: number, naturalHeight: number) {
  Object.defineProperty(image, 'complete', { value: true });
  Object.defineProperty(image, 'naturalWidth', { value: naturalWidth });
  Object.defineProperty(image, 'naturalHeight', { value: naturalHeight });
  return image;
}

function unloaded(image: HTMLImageElement): HTMLImageElement {
  Object.defineProperty(image, 'complete', { value: false });
  return image;
}

function image(html: string): HTMLImageElement {
  return articleHost(html).querySelector('img')!;
}

function markup(caption: LightboxCaption | null): string | null {
  if (caption === null || typeof caption === 'string') return caption;
  const holder = document.createElement('div');
  holder.append(...caption.map((node) => node.cloneNode(true)));
  return holder.innerHTML;
}

describe('bodyPictureSlide', () => {
  it('sizes a loaded picture from its widest version', () => {
    const srcset = 'https://x.test/a-800.jpg 800w, https://x.test/a-2000.jpg 2000w';
    const picture = loaded(
      image(`<img src="https://x.test/a.jpg" alt="Harbour" data-srcset=" ${srcset} ">`),
      800,
      450,
    );

    expect(bodyPictureSlide(picture, COLUMN)).toEqual({
      src: 'https://x.test/a.jpg',
      srcset,
      width: 2000,
      height: 1125,
      sizeKnown: true,
      alt: 'Harbour',
      caption: null,
      origin: picture,
    });
  });

  it('offers the loaded inline file when it is wider than every version', () => {
    const picture = loaded(
      image('<img src="https://x.test/a.jpg" data-srcset="https://x.test/a-800.jpg 800w">'),
      1600,
      800,
    );

    const slide = bodyPictureSlide(picture, COLUMN);

    expect(slide.srcset).toBe('https://x.test/a-800.jpg 800w, https://x.test/a.jpg 1600w');
    expect(slide.width).toBe(1600);
    expect(slide.height).toBe(800);
  });

  it('adds no inline candidate when a version is at least as wide', () => {
    const srcset = 'https://x.test/a-1600.jpg 1600w';
    const picture = loaded(
      image(`<img src="https://x.test/a.jpg" data-srcset="${srcset}">`),
      1600,
      800,
    );

    expect(bodyPictureSlide(picture, COLUMN).srcset).toBe(srcset);
  });

  it('falls back to the natural width without versions', () => {
    const picture = loaded(image('<img src="https://x.test/a.jpg">'), 800, 600);

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      width: 800,
      height: 600,
      srcset: null,
      sizeKnown: true,
    });
  });

  it('gives an unloaded picture a placeholder from its attributes', () => {
    const picture = unloaded(image('<img src="https://x.test/a.jpg" width="1200" height="800">'));

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      width: 1200,
      height: 800,
      sizeKnown: false,
    });
  });

  it('gives an unloaded picture without attributes a 4:3 placeholder at the column width', () => {
    const picture = unloaded(image('<img src="https://x.test/a.jpg">'));

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      width: 700,
      height: 525,
      sizeKnown: false,
    });
  });

  it('scales the declared shape to the widest version', () => {
    const picture = unloaded(
      image(
        '<img src="https://x.test/a.jpg" width="600" height="400" ' +
          'data-srcset="https://x.test/a-1500.jpg 1500w">',
      ),
    );

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({ width: 1500, height: 1000 });
  });

  it('leaves a declared shape the loaded picture disagrees with for the lightbox to correct', () => {
    const picture = loaded(
      image('<img src="https://x.test/a.jpg" width="600" height="400">'),
      800,
      600,
    );

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      width: 600,
      height: 400,
      sizeKnown: false,
    });
  });

  it('ignores declared sizes that are not whole pixels', () => {
    const picture = unloaded(image('<img src="https://x.test/a.jpg" width="100%" height="auto">'));

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({ width: 700, height: 525 });
  });

  it('opens the linked image file when there are no versions', () => {
    const picture = loaded(
      image('<a href="https://x.test/big.jpg"><img src="https://x.test/small.jpg"></a>'),
      400,
      300,
    );

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      src: 'https://x.test/big.jpg',
      srcset: null,
      sizeKnown: false,
    });
  });

  it('lets the versions win over the linked file', () => {
    const srcset = 'https://x.test/small-1600.jpg 1600w';
    const picture = loaded(
      image(
        `<a href="https://x.test/big.jpg"><img src="https://x.test/small.jpg" data-srcset="${srcset}"></a>`,
      ),
      400,
      300,
    );

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      src: 'https://x.test/small.jpg',
      srcset,
      sizeKnown: true,
    });
  });

  it('opens the linked file when no version survives vetting', () => {
    const picture = loaded(
      image(
        '<a href="https://x.test/big.jpg">' +
          '<img src="https://x.test/small.jpg" data-srcset="javascript:alert(1) 800w"></a>',
      ),
      400,
      300,
    );

    expect(bodyPictureSlide(picture, COLUMN)).toMatchObject({
      src: 'https://x.test/big.jpg',
      srcset: null,
    });
  });

  it('never hands an unsafe version to the lightbox', () => {
    const picture = loaded(
      image(
        '<img src="https://x.test/a.jpg" ' +
          'data-srcset="data:image/png;base64,AAAA 400w, https://x.test/a-900.jpg 900w">',
      ),
      400,
      300,
    );

    expect(bodyPictureSlide(picture, COLUMN).srcset).toBe('https://x.test/a-900.jpg 900w');
  });

  it('opens a proxied picture from its recovered bytes without versions', () => {
    const bytes = (): Promise<Blob | null> => Promise.resolve(new Blob(['png']));
    const picture = loaded(
      image(
        `<a href="https://x.test/big.jpg"><img src="blob:${location.origin}/7f3" ` +
          'data-srcset="https://x.test/a-2000.jpg 2000w"></a>',
      ),
      640,
      480,
    );

    expect(bodyPictureSlide(picture, { columnWidth: 700, proxiedBytes: bytes })).toMatchObject({
      src: bytes,
      srcset: null,
      width: 640,
      height: 480,
      sizeKnown: true,
    });
  });
});

describe('pictureCaption', () => {
  it("takes the figure's figcaption", () => {
    const picture = image(
      '<figure><img src="https://x.test/a.jpg" alt="IMG_0042.jpg" title="Tip">' +
        '<figcaption>The <em>harbour</em> at dawn</figcaption></figure>',
    );

    expect(markup(pictureCaption(picture))).toBe('The <em>harbour</em> at dawn');
  });

  it('leaves the article figcaption in place', () => {
    const host = articleHost(
      '<figure><img src="https://x.test/a.jpg"><figcaption>Harbour</figcaption></figure>',
    );

    pictureCaption(host.querySelector('img')!);

    expect(host.querySelector('figcaption')!.textContent).toBe('Harbour');
  });

  it('takes the title without a figcaption', () => {
    const picture = image('<figure><img src="https://x.test/a.jpg" title=" Harbour "></figure>');

    expect(pictureCaption(picture)).toBe('Harbour');
  });

  it('never shows the alt', () => {
    expect(pictureCaption(image('<img src="https://x.test/a.jpg" alt="IMG_0042.jpg">'))).toBeNull();
  });

  it('skips an empty figcaption and title', () => {
    const picture = image(
      '<figure><img src="https://x.test/a.jpg" title="  "><figcaption> </figcaption></figure>',
    );

    expect(pictureCaption(picture)).toBeNull();
  });

  it("takes a slideshow slide's own caption with its link", () => {
    const host = articleHost(
      '<figure class="reader-slideshow"><figcaption>Gallery</figcaption><ol>' +
        '<li><img src="https://x.test/1.jpg"><a href="https://x.test/credit">Photo: Ana</a></li>' +
        '<li><img src="https://x.test/2.jpg"><p>Second</p></li></ol></figure>',
    );
    const [first, second] = Array.from(host.querySelectorAll('img'));

    expect(markup(pictureCaption(first))).toBe('<a href="https://x.test/credit">Photo: Ana</a>');
    expect(markup(pictureCaption(second))).toBe('<p>Second</p>');
  });

  it('falls back to the slideshow title', () => {
    const picture = image(
      '<figure class="reader-slideshow"><figcaption> Gallery </figcaption><ol>' +
        '<li><img src="https://x.test/1.jpg"></li></ol></figure>',
    );

    expect(pictureCaption(picture)).toBe('Gallery');
  });
});

describe('widestCandidateWidth', () => {
  it('reads the largest width descriptor', () => {
    expect(widestCandidateWidth('https://x.test/b.jpg 1600w, https://x.test/a.jpg 800w')).toBe(
      1600,
    );
  });

  it('ignores a width that vetting drops', () => {
    expect(widestCandidateWidth('javascript:alert(1) 4000w, https://x.test/a.jpg 800w')).toBe(800);
  });

  it('is null for density candidates or no list', () => {
    expect(widestCandidateWidth('https://x.test/a.jpg 2x')).toBeNull();
    expect(widestCandidateWidth(null)).toBeNull();
  });
});

describe('leadSlide', () => {
  const renditions = [
    { url: 'https://x.test/l-800.jpg', width: 800 },
    { url: 'https://x.test/l-1600.jpg', width: 1600 },
  ];

  it('opens the lead at its renditions', () => {
    const lead = loaded(
      image('<img class="lead-image" src="https://x.test/l.jpg" alt="">'),
      800,
      400,
    );

    expect(leadSlide(lead, renditions, null)).toEqual({
      src: 'https://x.test/l.jpg',
      srcset: 'https://x.test/l-800.jpg 800w, https://x.test/l-1600.jpg 1600w',
      width: 1600,
      height: 800,
      sizeKnown: true,
      alt: '',
      caption: null,
      origin: lead,
    });
  });

  it('opens the lead at its natural width without renditions', () => {
    const lead = loaded(image('<img src="https://x.test/l.jpg">'), 800, 400);

    expect(leadSlide(lead, [], null)).toMatchObject({ srcset: null, width: 800, height: 400 });
  });

  it('sizes an unloaded lead from its declared size', () => {
    const lead = unloaded(image('<img src="https://x.test/l.jpg" width="1200" height="600">'));

    expect(leadSlide(lead, [], null)).toMatchObject({
      width: 1200,
      height: 600,
      sizeKnown: false,
    });
  });

  it('opens a proxied lead from its bytes without renditions', () => {
    const bytes = (): Promise<Blob | null> => Promise.resolve(new Blob(['png']));
    const lead = loaded(image(`<img src="blob:${location.origin}/1">`), 800, 400);

    expect(leadSlide(lead, renditions, bytes)).toMatchObject({
      src: bytes,
      srcset: null,
      width: 800,
    });
  });
});

describe('postMediumSlide', () => {
  const medium: EntryMediumDto = {
    url: 'https://x.test/p.jpg',
    kind: 'image',
    width: 1200,
    height: 900,
    alt: 'Two donkeys',
  };

  it('opens the medium at its declared size with its description', () => {
    const shown = image('<img src="https://x.test/p-thumb.jpg">');

    expect(postMediumSlide(shown, medium, null)).toEqual({
      src: 'https://x.test/p.jpg',
      srcset: null,
      width: 1200,
      height: 900,
      sizeKnown: true,
      alt: 'Two donkeys',
      caption: 'Two donkeys',
      origin: shown,
    });
  });

  it('gives an undeclared, unloaded medium a 4:3 placeholder', () => {
    const shown = unloaded(image('<img src="https://x.test/p.jpg">'));
    const undeclared = { url: 'https://x.test/p.jpg', kind: 'image' as const };

    const slide = postMediumSlide(shown, undeclared, null);

    expect(slide.sizeKnown).toBe(false);
    expect(slide.width / slide.height).toBeCloseTo(4 / 3, 2);
    expect(slide.width).toBeGreaterThan(0);
  });

  it('takes the loaded size of an undeclared medium', () => {
    const shown = loaded(image('<img src="https://x.test/p.jpg">'), 640, 480);

    expect(postMediumSlide(shown, { url: 'https://x.test/p.jpg' }, null)).toMatchObject({
      width: 640,
      height: 480,
      sizeKnown: false,
    });
  });

  it('shows no caption for an empty description', () => {
    const shown = image('<img src="https://x.test/p.jpg">');

    expect(postMediumSlide(shown, { ...medium, alt: '' }, null)).toMatchObject({
      alt: '',
      caption: null,
    });
  });

  it('opens a proxied medium from its bytes', () => {
    const bytes = (): Promise<Blob | null> => Promise.resolve(new Blob(['png']));
    const shown = image(`<img src="blob:${location.origin}/2">`);

    expect(postMediumSlide(shown, medium, bytes).src).toBe(bytes);
  });
});
