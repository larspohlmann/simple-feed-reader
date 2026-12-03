import type PhotoSwipe from 'photoswipe';
import { FakePhotoSwipe, FakeSlide } from '../../../testing/fake-photoswipe';
import { placeCaption, registerCaptionElement } from './lightbox-caption';
import { LightboxCaption } from './lightbox-slide';

describe('placeCaption', () => {
  it('places the caption right under the image', () => {
    expect(
      placeCaption({
        imageBottom: 500,
        viewportHeight: 800,
        captionHeight: 60,
        zoomedPastFit: false,
      }),
    ).toEqual({ kind: 'below', top: 500 });
  });

  it('still fits when it ends at the viewport edge', () => {
    expect(
      placeCaption({
        imageBottom: 740,
        viewportHeight: 800,
        captionHeight: 60,
        zoomedPastFit: false,
      }),
    ).toEqual({ kind: 'below', top: 740 });
  });

  it('lays it over the bottom when there is no room', () => {
    expect(
      placeCaption({
        imageBottom: 760,
        viewportHeight: 800,
        captionHeight: 60,
        zoomedPastFit: false,
      }),
    ).toEqual({ kind: 'overlay' });
  });

  it('hides it while zoomed past fit', () => {
    expect(
      placeCaption({
        imageBottom: 500,
        viewportHeight: 800,
        captionHeight: 60,
        zoomedPastFit: true,
      }),
    ).toEqual({ kind: 'hidden' });
  });
});

describe('registerCaptionElement', () => {
  const slideEndingAt = (bottom: number, zoomLevel = 1): FakeSlide => ({
    index: 0,
    pan: { x: 0, y: bottom - 400 * zoomLevel },
    height: 400,
    currZoomLevel: zoomLevel,
    zoomLevels: { initial: 1 },
    content: { element: document.createElement('img') },
  });

  const openWith = (captions: readonly (LightboxCaption | null)[]): FakePhotoSwipe => {
    const photoSwipe = new FakePhotoSwipe({ dataSource: captions.map(() => ({})), index: 0 });
    photoSwipe.currSlide = slideEndingAt(300);
    registerCaptionElement(photoSwipe as unknown as PhotoSwipe, (index) => captions[index] ?? null);
    photoSwipe.init();
    return photoSwipe;
  };

  afterEach(() => {
    document.body.replaceChildren();
  });

  it('shows the current slide caption as text directly under the image', () => {
    const caption = openWith(['<b>A cat</b>']).uiElement('caption');

    expect(caption.classList).toContain('app-lightbox-caption');
    expect(caption.textContent).toBe('<b>A cat</b>');
    expect(caption.children).toHaveLength(0);
    expect(caption.style.top).toBe('300px');
    expect(caption.classList).not.toContain('hidden');
  });

  it('places itself from the slide geometry while the image is still detached', () => {
    const photoSwipe = openWith(['A cat']);
    photoSwipe.currSlide = {
      ...slideEndingAt(0),
      pan: { x: 0, y: 100 },
      height: 400,
      currZoomLevel: 0.5,
      zoomLevels: { initial: 0.5 },
    };

    photoSwipe.dispatch('zoomPanUpdate');

    expect(photoSwipe.uiElement('caption').style.top).toBe('300px');
  });

  it('follows the slide that becomes current', () => {
    const photoSwipe = openWith(['First', 'Second']);

    photoSwipe.currIndex = 1;
    photoSwipe.dispatch('change');

    expect(photoSwipe.uiElement('caption').textContent).toBe('Second');
  });

  it('hides itself while the picture is zoomed past fit, and returns at fit', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');

    photoSwipe.currSlide = slideEndingAt(300, 2);
    photoSwipe.dispatch('zoomPanUpdate');
    expect(caption.classList).toContain('hidden');

    photoSwipe.currSlide = slideEndingAt(300);
    photoSwipe.dispatch('zoomPanUpdate');
    expect(caption.classList).not.toContain('hidden');
  });

  it('measures itself unhidden when resized while zoomed past fit', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');
    Object.defineProperty(caption, 'offsetHeight', {
      get: () => (caption.classList.contains('hidden') ? 0 : 60),
    });
    photoSwipe.currSlide = slideEndingAt(window.innerHeight - 30, 2);
    photoSwipe.dispatch('zoomPanUpdate');
    photoSwipe.dispatch('resize');

    photoSwipe.currSlide = slideEndingAt(window.innerHeight - 30);
    photoSwipe.dispatch('zoomPanUpdate');

    expect(caption.classList).toContain('overlay');
  });

  it('touches neither layout nor classes on a pan frame that changes no placement', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');
    const measured = jest.fn(() => 60);
    Object.defineProperty(caption, 'offsetHeight', { get: measured });
    const toggle = jest.spyOn(caption.classList, 'toggle');
    photoSwipe.currSlide = slideEndingAt(300, 2);

    photoSwipe.dispatch('zoomPanUpdate');
    photoSwipe.currSlide = slideEndingAt(320, 2);
    photoSwipe.dispatch('zoomPanUpdate');

    expect(measured).not.toHaveBeenCalled();
    expect(toggle).toHaveBeenCalledTimes(2);
    expect(caption.classList).toContain('hidden');
  });

  it('moves over the viewport bottom when a resize leaves no room', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');
    photoSwipe.currSlide = slideEndingAt(window.innerHeight + 1);

    photoSwipe.dispatch('resize');

    expect(caption.classList).toContain('overlay');
    expect(caption.style.top).toBe('');
  });

  it('repositions once the slide finishes loading', () => {
    const photoSwipe = openWith(['A cat']);
    photoSwipe.currSlide = slideEndingAt(420);

    photoSwipe.dispatch('loadComplete');

    expect(photoSwipe.uiElement('caption').style.top).toBe('420px');
  });

  describe('shows that a long caption scrolls', () => {
    const scrollBox = (caption: HTMLElement, scrollHeight: number): void => {
      Object.defineProperty(caption, 'clientHeight', { value: 100 });
      Object.defineProperty(caption, 'scrollHeight', { value: scrollHeight });
    };

    it('marks more text below', () => {
      const photoSwipe = openWith(['A long caption']);
      const caption = photoSwipe.uiElement('caption');
      scrollBox(caption, 300);

      photoSwipe.dispatch('change');

      expect(caption.classList).toContain('more-below');
    });

    it('leaves a caption that fits unmarked', () => {
      const photoSwipe = openWith(['A cat']);
      const caption = photoSwipe.uiElement('caption');
      scrollBox(caption, 100);

      photoSwipe.dispatch('change');

      expect(caption.classList).not.toContain('more-below');
    });

    it('drops the mark once scrolled to the end', () => {
      const photoSwipe = openWith(['A long caption']);
      const caption = photoSwipe.uiElement('caption');
      scrollBox(caption, 300);
      photoSwipe.dispatch('change');

      caption.scrollTop = 200;
      caption.dispatchEvent(new Event('scroll'));

      expect(caption.classList).not.toContain('more-below');
    });

    it('keeps the wheel for scrolling when it scrolls, which PhotoSwipe would cancel to zoom', () => {
      const photoSwipe = openWith(['A long caption']);
      const caption = photoSwipe.uiElement('caption');
      const rootWheel = jest.fn();
      caption.parentElement?.addEventListener('wheel', rootWheel);

      scrollBox(caption, 300);
      caption.dispatchEvent(new Event('wheel', { bubbles: true }));

      expect(rootWheel).not.toHaveBeenCalled();
    });

    it('lets the wheel zoom over a caption that fits', () => {
      const photoSwipe = openWith(['A cat']);
      const caption = photoSwipe.uiElement('caption');
      const rootWheel = jest.fn();
      caption.parentElement?.addEventListener('wheel', rootWheel);

      scrollBox(caption, 100);
      caption.dispatchEvent(new Event('wheel', { bubbles: true }));

      expect(rootWheel).toHaveBeenCalled();
    });

    it('starts the next slide caption at its top', () => {
      const photoSwipe = openWith(['A long caption', 'Another long caption']);
      const caption = photoSwipe.uiElement('caption');
      scrollBox(caption, 300);
      caption.scrollTop = 200;

      photoSwipe.currIndex = 1;
      photoSwipe.dispatch('change');

      expect(caption.scrollTop).toBe(0);
      expect(caption.classList).toContain('more-below');
    });
  });

  it('stays hidden for a slide without a caption', () => {
    const caption = openWith([null]).uiElement('caption');

    expect(caption.childNodes).toHaveLength(0);
    expect(caption.classList).toContain('hidden');
  });

  describe('reserves room for the caption under the picture', () => {
    const viewport = { x: 1000, y: 900 };
    const captionHeights = new Map([
      ['A cat', 60],
      ['A long story', 400],
    ]);
    let measured: jest.SpyInstance<number, []>;

    beforeEach(() => {
      measured = jest
        .spyOn(HTMLElement.prototype, 'offsetHeight', 'get')
        .mockImplementation(function (this: HTMLElement) {
          return captionHeights.get(this.textContent ?? '') ?? 0;
        });
    });

    afterEach(() => {
      measured.mockRestore();
    });

    const reservedBottom = (photoSwipe: FakePhotoSwipe, index: number, size = viewport) =>
      photoSwipe.options.paddingFn?.(size, {}, index);

    it('reserves the slide caption height at the bottom', () => {
      const photoSwipe = openWith(['A cat', null]);

      expect(reservedBottom(photoSwipe, 0)).toEqual({ top: 0, right: 0, bottom: 60, left: 0 });
      expect(reservedBottom(photoSwipe, 1)).toMatchObject({ bottom: 0 });
    });

    it('measures off-screen, leaving the shown caption alone', () => {
      const photoSwipe = openWith(['First', 'A cat']);

      reservedBottom(photoSwipe, 1);

      expect(photoSwipe.uiElement('caption').textContent).toBe('First');
    });

    it('reserves nothing for a caption taller than a third of the viewport', () => {
      const photoSwipe = openWith(['A long story']);

      expect(reservedBottom(photoSwipe, 0)).toMatchObject({ bottom: 0 });
    });

    it('measures a caption once per viewport width', () => {
      const photoSwipe = openWith(['A cat']);
      measured.mockClear();

      reservedBottom(photoSwipe, 0);
      reservedBottom(photoSwipe, 0);
      expect(measured).toHaveBeenCalledTimes(1);

      reservedBottom(photoSwipe, 0, { x: 400, y: 900 });
      expect(measured).toHaveBeenCalledTimes(2);
    });
  });
});
