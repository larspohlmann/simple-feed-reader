import { NgZone } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import en from '../../../../public/i18n/en.json';
import { FakePhotoSwipe } from '../../../testing/fake-photoswipe';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ImageLightbox } from './image-lightbox.service';
import { LightboxGallery, LightboxSlide } from './lightbox-slide';
import { PHOTOSWIPE_LOADER, PhotoSwipeLoadFailedError } from './photoswipe-loader';

const slide = (overrides: Partial<LightboxSlide> = {}): LightboxSlide => ({
  src: 'https://x.test/a.jpg',
  srcset: null,
  width: 1600,
  height: 900,
  sizeKnown: true,
  alt: '',
  caption: null,
  origin: null,
  ...overrides,
});

const galleryOf = (slides: readonly LightboxSlide[], index = 0): LightboxGallery => ({
  slides,
  index,
});

const loadedImage = (naturalWidth: number, naturalHeight: number): HTMLImageElement => {
  const image = document.createElement('img');
  Object.defineProperty(image, 'naturalWidth', { value: naturalWidth });
  Object.defineProperty(image, 'naturalHeight', { value: naturalHeight });
  return image;
};

describe('ImageLightbox', () => {
  let loader: jest.Mock;
  let lightbox: ImageLightbox;

  beforeEach(() => {
    FakePhotoSwipe.instances.length = 0;
    loader = jest.fn(() => Promise.resolve(FakePhotoSwipe.asPhotoSwipeClass()));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting({ langs: { en } })],
      providers: [{ provide: PHOTOSWIPE_LOADER, useValue: loader }],
    });
    lightbox = TestBed.inject(ImageLightbox);
  });

  afterEach(() => {
    document.body.replaceChildren();
  });

  it('loads PhotoSwipe only on the first open', async () => {
    expect(loader).not.toHaveBeenCalled();

    await lightbox.open(galleryOf([slide()]));
    await lightbox.open(galleryOf([slide()]));

    expect(loader).toHaveBeenCalledTimes(1);
  });

  it('loads again after a failed load', async () => {
    loader.mockReturnValueOnce(Promise.reject(new Error('offline')));

    await expect(lightbox.open(galleryOf([slide()]))).rejects.toBeInstanceOf(
      PhotoSwipeLoadFailedError,
    );
    await lightbox.open(galleryOf([slide()]));

    expect(loader).toHaveBeenCalledTimes(2);
    expect(FakePhotoSwipe.instances).toHaveLength(1);
  });

  it('hands PhotoSwipe the slides with loop and the stock counter off', async () => {
    const cat = slide({
      srcset: 'https://x.test/a-800.jpg 800w',
      alt: 'A cat',
      caption: 'Not handed over',
      origin: document.createElement('img'),
    });

    await lightbox.open(galleryOf([cat, slide({ src: 'https://x.test/b.jpg' })], 1));

    const photoSwipe = FakePhotoSwipe.latest();
    expect(photoSwipe.slideData()[0]).toEqual({
      src: 'https://x.test/a.jpg',
      srcset: 'https://x.test/a-800.jpg 800w',
      width: 1600,
      height: 900,
      alt: 'A cat',
    });
    expect(photoSwipe.slideData()[1]).not.toHaveProperty('srcset');
    expect(photoSwipe.options).toMatchObject({
      index: 1,
      loop: false,
      counter: false,
      wheelToZoom: true,
      returnFocus: false,
      bgOpacity: 1,
      mainClass: 'app-lightbox',
    });
    expect(photoSwipe.init).toHaveBeenCalledTimes(1);
  });

  describe('on the spring (#2934)', () => {
    beforeEach(() => {
      document.documentElement.style.setProperty('--spring', 'linear(0, 1.06, 1)');
      document.documentElement.style.setProperty('--spring-duration', '0.53s');
    });

    afterEach(() => {
      document.documentElement.style.removeProperty('--spring');
      document.documentElement.style.removeProperty('--spring-duration');
    });

    it('opens on PhotoSwipe’s own fade: a spring cannot show in opacity', async () => {
      await lightbox.open(galleryOf([slide()]));

      const { options } = FakePhotoSwipe.latest();
      expect(options).not.toHaveProperty('easing');
      expect(options).not.toHaveProperty('showAnimationDuration');
    });

    it('zooms on the spring once it is open', async () => {
      await lightbox.open(galleryOf([slide()]));
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('openingAnimationEnd');

      expect(photoSwipe.options).toMatchObject({
        easing: 'linear(0, 1.06, 1)',
        zoomAnimationDuration: 530,
      });
    });

    it('slides between pictures on the panel spring: the strip crosses the screen (#3032)', async () => {
      const root = document.documentElement.style;
      root.setProperty('--spring-panel', 'linear(0, 1.027, 1)');
      root.setProperty('--spring-panel-duration', '0.32s');
      Object.assign(globalThis, {
        DOMMatrixReadOnly: class {
          readonly m41 = 0;
        },
      });
      await lightbox.open(galleryOf([slide(), slide()]));
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.goTo(1);

      expect(photoSwipe.animations.startTransition).toHaveBeenCalledWith(
        expect.objectContaining({ easing: 'linear(0, 1.027, 1)', duration: 320 }),
      );
      root.removeProperty('--spring-panel');
      root.removeProperty('--spring-panel-duration');
      Reflect.deleteProperty(globalThis, 'DOMMatrixReadOnly');
    });

    it('closes on PhotoSwipe’s own curve, as exits do', async () => {
      await lightbox.open(galleryOf([slide()]));
      const photoSwipe = FakePhotoSwipe.latest();
      photoSwipe.dispatch('openingAnimationEnd');

      photoSwipe.dispatch('close');

      expect(photoSwipe.options.easing).toBe('cubic-bezier(.4,0,.22,1)');
      expect(photoSwipe.options).not.toHaveProperty('hideAnimationDuration');
    });
  });

  it('labels its controls in the active language', async () => {
    await lightbox.open(galleryOf([slide()]));

    expect(FakePhotoSwipe.latest().options).toMatchObject({
      closeTitle: 'Close',
      arrowPrevTitle: 'Previous picture',
      arrowNextTitle: 'Next picture',
      zoomTitle: 'Zoom',
      errorMsg: 'The picture could not be loaded.',
      arrowPrevSVG:
        '<span class="material-symbols-outlined" aria-hidden="true">chevron_left</span>',
      arrowNextSVG:
        '<span class="material-symbols-outlined" aria-hidden="true">chevron_right</span>',
      closeSVG: '<span class="material-symbols-outlined" aria-hidden="true">close</span>',
      zoomSVG: '<span class="material-symbols-outlined" aria-hidden="true">zoom_in</span>',
    });
  });

  it('shows the position as current / total', async () => {
    await lightbox.open(galleryOf([slide(), slide()]));
    const photoSwipe = FakePhotoSwipe.latest();

    photoSwipe.currIndex = 1;
    photoSwipe.dispatch('change');

    const position = photoSwipe.uiElement('position');
    expect(position.textContent).toBe('2 / 2');
    expect(position.getAttribute('aria-label')).toBe('Picture 2 of 2');
  });

  it('opening a second gallery closes the first', async () => {
    await lightbox.open(galleryOf([slide()]));
    const first = FakePhotoSwipe.latest();

    await lightbox.open(galleryOf([slide()]));

    expect(first.close).toHaveBeenCalledTimes(1);
    expect(FakePhotoSwipe.latest().close).not.toHaveBeenCalled();
  });

  it('a superseded session closes nothing', async () => {
    const firstSession = await lightbox.open(galleryOf([slide()]));
    const first = FakePhotoSwipe.latest();
    await lightbox.open(galleryOf([slide()]));

    firstSession?.close();

    expect(first.close).toHaveBeenCalledTimes(1);
    expect(FakePhotoSwipe.latest().close).not.toHaveBeenCalled();
  });

  it('closes its own lightbox while it is open', async () => {
    const session = await lightbox.open(galleryOf([slide()]));

    session?.close();

    expect(FakePhotoSwipe.latest().close).toHaveBeenCalledTimes(1);
  });

  it('a session whose lightbox was already destroyed closes nothing', async () => {
    const session = await lightbox.open(galleryOf([slide()]));
    FakePhotoSwipe.latest().dispatch('destroy');

    session?.close();

    expect(FakePhotoSwipe.latest().close).not.toHaveBeenCalled();
  });

  describe('with proxy bytes', () => {
    beforeEach(() => {
      (URL as unknown as { createObjectURL: unknown }).createObjectURL = jest.fn(() => 'blob:x');
      (URL as unknown as { revokeObjectURL: unknown }).revokeObjectURL = jest.fn();
    });

    it('turns proxy bytes into an object URL and revokes it on destroy', async () => {
      const bytes = new Blob(['image'], { type: 'image/jpeg' });

      await lightbox.open(galleryOf([slide({ src: () => Promise.resolve(bytes) })]));
      const photoSwipe = FakePhotoSwipe.latest();

      expect(URL.createObjectURL).toHaveBeenCalledWith(bytes);
      expect(photoSwipe.slideData()[0].src).toBe('blob:x');
      expect(URL.revokeObjectURL).not.toHaveBeenCalled();

      photoSwipe.dispatch('destroy');

      expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:x');
    });
  });

  it('drops the slides without a web source and opens at the clicked one', async () => {
    const clicked = slide({ src: 'https://x.test/c.jpg' });
    const gallery = galleryOf(
      [
        slide({ src: 'javascript:alert(1)' }),
        slide({ src: 'blob:https://x.test/1' }),
        clicked,
        slide({ src: 'data:image/png;base64,AAAA' }),
      ],
      2,
    );

    await lightbox.open(gallery);

    const photoSwipe = FakePhotoSwipe.latest();
    expect(photoSwipe.slideData().map(({ src }) => src)).toEqual(['https://x.test/c.jpg']);
    expect(photoSwipe.options.index).toBe(0);
  });

  it('drops a slide whose bytes could not be fetched', async () => {
    const gallery = galleryOf(
      [slide({ src: () => Promise.resolve(null) }), slide({ src: 'https://x.test/b.jpg' })],
      1,
    );

    await lightbox.open(gallery);

    const photoSwipe = FakePhotoSwipe.latest();
    expect(photoSwipe.slideData().map(({ src }) => src)).toEqual(['https://x.test/b.jpg']);
    expect(photoSwipe.options.index).toBe(0);
  });

  it('opens nothing when the clicked slide has no web source', async () => {
    const unsafe = galleryOf([slide(), slide({ src: 'javascript:alert(1)' })], 1);
    const unfetched = galleryOf([slide({ src: () => Promise.resolve(null) }), slide()], 0);

    await expect(lightbox.open(unsafe)).resolves.toBeNull();
    await expect(lightbox.open(unfetched)).resolves.toBeNull();

    expect(loader).not.toHaveBeenCalled();
    expect(FakePhotoSwipe.instances).toHaveLength(0);
  });

  it('settles the session once PhotoSwipe is destroyed', async () => {
    const session = await lightbox.open(galleryOf([slide()]));
    const closed = jest.fn();
    void session?.closed.then(closed);

    await Promise.resolve();
    expect(closed).not.toHaveBeenCalled();

    FakePhotoSwipe.latest().dispatch('destroy');
    await Promise.resolve();

    expect(closed).toHaveBeenCalledTimes(1);
  });

  it('accepts an upper-case web scheme', async () => {
    await lightbox.open(galleryOf([slide({ src: 'HTTPS://x.test/a.jpg' })]));

    expect(FakePhotoSwipe.latest().slideData()[0].src).toBe('HTTPS://x.test/a.jpg');
  });

  describe('corrects a placeholder size once the slide loads', () => {
    it('takes the natural size without versions, once per slide', async () => {
      await lightbox.open(
        galleryOf([slide({ sizeKnown: false, srcset: null, width: 800, height: 600 })]),
      );
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('loadComplete', {
        content: { index: 0, element: loadedImage(1600, 900) },
      });
      await Promise.resolve();

      expect(photoSwipe.slideData()[0]).toMatchObject({ width: 1600, height: 900 });
      expect(photoSwipe.refreshSlideContent).toHaveBeenCalledTimes(1);
      expect(photoSwipe.refreshSlideContent).toHaveBeenCalledWith(0);

      photoSwipe.dispatch('loadComplete', {
        content: { index: 0, element: loadedImage(1600, 900) },
      });
      await Promise.resolve();

      expect(photoSwipe.refreshSlideContent).toHaveBeenCalledTimes(1);
    });

    it('keeps the widest version width and takes the natural aspect', async () => {
      await lightbox.open(
        galleryOf([
          slide(),
          slide({
            sizeKnown: false,
            srcset: 'https://x.test/a-2000.jpg 2000w',
            width: 2000,
            height: 1500,
          }),
        ]),
      );
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('loadComplete', {
        content: { index: 1, element: loadedImage(1600, 900) },
      });
      await Promise.resolve();

      expect(photoSwipe.slideData()[1]).toMatchObject({ width: 2000, height: 1125 });
      expect(photoSwipe.refreshSlideContent).toHaveBeenCalledWith(1);
    });

    it('leaves a known size alone', async () => {
      await lightbox.open(galleryOf([slide({ width: 1600, height: 900 })]));
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('loadComplete', {
        content: { index: 0, element: loadedImage(800, 800) },
      });
      await Promise.resolve();

      expect(photoSwipe.slideData()[0]).toMatchObject({ width: 1600, height: 900 });
      expect(photoSwipe.refreshSlideContent).not.toHaveBeenCalled();
    });

    it('refreshes only after PhotoSwipe has finished appending the slide that loaded', async () => {
      await lightbox.open(galleryOf([slide({ sizeKnown: false, width: 800, height: 600 })]));
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('loadComplete', {
        content: { index: 0, element: loadedImage(1600, 900) },
      });

      expect(photoSwipe.refreshSlideContent).not.toHaveBeenCalled();
      await Promise.resolve();
      expect(photoSwipe.refreshSlideContent).toHaveBeenCalledWith(0);
    });

    it('refreshes nothing once PhotoSwipe is being destroyed', async () => {
      await lightbox.open(galleryOf([slide({ sizeKnown: false, width: 800, height: 600 })]));
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('loadComplete', {
        content: { index: 0, element: loadedImage(1600, 900) },
      });
      photoSwipe.isDestroying = true;
      await Promise.resolve();

      expect(photoSwipe.refreshSlideContent).not.toHaveBeenCalled();
    });

    it('waits for a slide that failed to load', async () => {
      await lightbox.open(galleryOf([slide({ sizeKnown: false, width: 800, height: 600 })]));
      const photoSwipe = FakePhotoSwipe.latest();

      photoSwipe.dispatch('loadComplete', { content: { index: 0, element: loadedImage(0, 0) } });
      await Promise.resolve();

      expect(photoSwipe.slideData()[0]).toMatchObject({ width: 800, height: 600 });
      expect(photoSwipe.refreshSlideContent).not.toHaveBeenCalled();
    });
  });

  it('corrects a slide PhotoSwipe preloaded once it becomes current', async () => {
    await lightbox.open(
      galleryOf([slide(), slide(), slide({ sizeKnown: false, width: 800, height: 600 })]),
    );
    const photoSwipe = FakePhotoSwipe.latest();
    photoSwipe.currIndex = 2;
    photoSwipe.currSlide = {
      index: 2,
      pan: { x: 0, y: 0 },
      height: 600,
      currZoomLevel: 1,
      zoomLevels: { initial: 1 },
      content: { element: loadedImage(1600, 900) },
    };

    photoSwipe.dispatch('change');
    photoSwipe.dispatch('change');
    await Promise.resolve();

    expect(photoSwipe.slideData()[2]).toMatchObject({ width: 1600, height: 900 });
    expect(photoSwipe.refreshSlideContent).toHaveBeenCalledTimes(1);
    expect(photoSwipe.refreshSlideContent).toHaveBeenCalledWith(2);
  });

  it('runs PhotoSwipe outside the Angular zone', async () => {
    const zone = TestBed.inject(NgZone);
    expect(zone.run(() => NgZone.isInAngularZone())).toBe(true);

    await zone.run(() => lightbox.open(galleryOf([slide()])));
    const first = FakePhotoSwipe.latest();
    const second = await zone.run(() => lightbox.open(galleryOf([slide()])));
    zone.run(() => second?.close());

    expect(Object.fromEntries(first.angularZoneAt)).toEqual({
      construct: false,
      init: false,
      close: false,
    });
    expect(FakePhotoSwipe.latest().angularZoneAt.get('close')).toBe(false);
  });

  it('returns focus to the opening picture on destroy', async () => {
    const other = document.createElement('img');
    const opening = document.createElement('img');
    opening.tabIndex = 0;
    document.body.append(other, opening);
    const focus = jest.spyOn(opening, 'focus');

    await lightbox.open(galleryOf([slide({ origin: other }), slide({ origin: opening })], 1));
    FakePhotoSwipe.latest().dispatch('destroy');

    expect(document.activeElement).toBe(opening);
    expect(focus).toHaveBeenCalledWith({ preventScroll: true });
  });

  it('a superseded lightbox gives no focus back', async () => {
    const opening = document.createElement('img');
    opening.tabIndex = 0;
    document.body.append(opening);
    await lightbox.open(galleryOf([slide({ origin: opening })]));
    const first = FakePhotoSwipe.latest();
    await lightbox.open(galleryOf([slide()]));

    first.dispatch('destroy');

    expect(document.activeElement).not.toBe(opening);
  });

  it('renders a copy of the caption nodes with their link kept', async () => {
    const figcaption = document.createElement('figcaption');
    figcaption.innerHTML = '<a href="https://x.test/">Credit</a>';

    await lightbox.open(galleryOf([slide({ caption: Array.from(figcaption.childNodes) })]));

    const element = FakePhotoSwipe.latest().uiElement('caption');
    expect(element.querySelector('a[href="https://x.test/"]')?.textContent).toBe('Credit');
    expect(figcaption.childNodes).toHaveLength(1);
  });
});
