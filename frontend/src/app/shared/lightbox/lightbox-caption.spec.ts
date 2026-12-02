import type PhotoSwipe from 'photoswipe';
import { FakePhotoSwipe } from '../../../testing/fake-photoswipe';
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
  const imageWithBottom = (bottom: number): HTMLElement => {
    const image = document.createElement('img');
    image.getBoundingClientRect = () => ({ bottom }) as DOMRect;
    return image;
  };

  const openWith = (captions: readonly (LightboxCaption | null)[]): FakePhotoSwipe => {
    const photoSwipe = new FakePhotoSwipe({ dataSource: captions.map(() => ({})), index: 0 });
    photoSwipe.currSlide = {
      currZoomLevel: 1,
      zoomLevels: { initial: 1 },
      content: { element: imageWithBottom(300) },
    };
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

  it('follows the slide that becomes current', () => {
    const photoSwipe = openWith(['First', 'Second']);

    photoSwipe.currIndex = 1;
    photoSwipe.dispatch('change');

    expect(photoSwipe.uiElement('caption').textContent).toBe('Second');
  });

  it('hides itself while the picture is zoomed past fit, and returns at fit', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');
    const slide = photoSwipe.currSlide!;

    photoSwipe.currSlide = { ...slide, currZoomLevel: 2 };
    photoSwipe.dispatch('zoomPanUpdate');
    expect(caption.classList).toContain('hidden');

    photoSwipe.currSlide = slide;
    photoSwipe.dispatch('zoomPanUpdate');
    expect(caption.classList).not.toContain('hidden');
  });

  it('measures itself unhidden when zooming back to fit', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');
    Object.defineProperty(caption, 'offsetHeight', {
      get: () => (caption.classList.contains('hidden') ? 0 : 60),
    });
    const slide = {
      ...photoSwipe.currSlide!,
      content: { element: imageWithBottom(window.innerHeight - 30) },
    };
    photoSwipe.currSlide = { ...slide, currZoomLevel: 2 };
    photoSwipe.dispatch('zoomPanUpdate');

    photoSwipe.currSlide = slide;
    photoSwipe.dispatch('zoomPanUpdate');

    expect(caption.classList).toContain('overlay');
  });

  it('moves over the viewport bottom when a resize leaves no room', () => {
    const photoSwipe = openWith(['A cat']);
    const caption = photoSwipe.uiElement('caption');
    photoSwipe.currSlide = {
      ...photoSwipe.currSlide!,
      content: { element: imageWithBottom(window.innerHeight + 1) },
    };

    photoSwipe.dispatch('resize');

    expect(caption.classList).toContain('overlay');
    expect(caption.style.top).toBe('');
  });

  it('repositions once the slide finishes loading', () => {
    const photoSwipe = openWith(['A cat']);
    photoSwipe.currSlide = { ...photoSwipe.currSlide!, content: { element: imageWithBottom(420) } };

    photoSwipe.dispatch('loadComplete');

    expect(photoSwipe.uiElement('caption').style.top).toBe('420px');
  });

  it('stays hidden for a slide without a caption', () => {
    const caption = openWith([null]).uiElement('caption');

    expect(caption.childNodes).toHaveLength(0);
    expect(caption.classList).toContain('hidden');
  });
});
