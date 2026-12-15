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
    const openMeasured = (scrollHeight: number): HTMLElement => {
      const photoSwipe = openWith(['A caption', 'Another caption']);
      const caption = photoSwipe.uiElement('caption');
      Object.defineProperty(caption, 'clientHeight', { value: 100 });
      Object.defineProperty(caption, 'scrollHeight', { value: scrollHeight });
      caption.scrollTop = 200;
      photoSwipe.currIndex = 1;
      photoSwipe.dispatch('change');
      return caption;
    };

    it.each([
      [300, true],
      [100, false],
    ])('marks more text below a %ipx tall text in a 100px box: %s', (scrollHeight, marked) => {
      expect(openMeasured(scrollHeight).classList.contains('more-below')).toBe(marked);
    });

    it('starts the next slide caption at its top', () => {
      expect(openMeasured(300).scrollTop).toBe(0);
    });

    it('drops the mark once scrolled to the end', () => {
      const caption = openMeasured(300);

      caption.scrollTop = 200;
      caption.dispatchEvent(new Event('scroll'));

      expect(caption.classList).not.toContain('more-below');
    });

    it.each([
      [300, false],
      [100, true],
    ])(
      'over a %ipx tall text in a 100px box, PhotoSwipe gets the wheel to zoom: %s',
      (scrollHeight, reachesPhotoSwipe) => {
        const caption = openMeasured(scrollHeight);
        const rootWheel = jest.fn();
        caption.parentElement?.addEventListener('wheel', rootWheel);

        caption.dispatchEvent(new Event('wheel', { bubbles: true }));

        expect(rootWheel.mock.calls.length > 0).toBe(reachesPhotoSwipe);
      },
    );
  });

  it('stays hidden for a slide without a caption', () => {
    const caption = openWith([null]).uiElement('caption');

    expect(caption.childNodes).toHaveLength(0);
    expect(caption.classList).toContain('hidden');
  });

  describe('reserves the caption height above and below the picture', () => {
    const viewport = { x: 1000, y: 900 };
    const captionHeights = new Map([
      ['A cat', 60],
      ['Just a sixth', 150],
      ['A long story', 151],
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

    const reservedRoom = (photoSwipe: FakePhotoSwipe, index: number, size = viewport) =>
      photoSwipe.options.paddingFn?.(size, {}, index);

    it('reserves it on both sides, so every picture keeps the same middle', () => {
      const photoSwipe = openWith(['A cat', null]);

      expect(reservedRoom(photoSwipe, 0)).toEqual({ top: 60, right: 0, bottom: 60, left: 0 });
      expect(reservedRoom(photoSwipe, 1)).toMatchObject({ top: 0, bottom: 0 });
    });

    it('measures off-screen, leaving the shown caption alone', () => {
      const photoSwipe = openWith(['First', 'A cat']);

      reservedRoom(photoSwipe, 1);

      expect(photoSwipe.uiElement('caption').textContent).toBe('First');
    });

    it('reserves nothing for a caption taller than a sixth of the viewport', () => {
      const photoSwipe = openWith(['Just a sixth', 'A long story']);

      expect(reservedRoom(photoSwipe, 0)).toMatchObject({ top: 150, bottom: 150 });
      expect(reservedRoom(photoSwipe, 1)).toMatchObject({ top: 0, bottom: 0 });
    });

    it('measures a caption once per viewport width', () => {
      const photoSwipe = openWith(['A cat']);
      measured.mockClear();

      reservedRoom(photoSwipe, 0);
      reservedRoom(photoSwipe, 0);
      expect(measured).toHaveBeenCalledTimes(1);

      reservedRoom(photoSwipe, 0, { x: 400, y: 900 });
      expect(measured).toHaveBeenCalledTimes(2);
    });
  });
});
