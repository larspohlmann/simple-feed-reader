import type PhotoSwipe from 'photoswipe';
import { FAKE_SLIDE_WIDTH, FakePhotoSwipe } from '../../../testing/fake-photoswipe';
import { slideOnSpring } from './lightbox-slide-motion';

const PANEL = { easing: 'linear(0, 1.027, 1)', duration: 320 };

/** jsdom has no DOMMatrix; the lightbox reads only the x translation of the computed transform. */
class TranslateMatrix {
  readonly m41: number;

  constructor(transform: string) {
    this.m41 = Number(/translate3d\((-?[\d.]+)px/.exec(transform)?.[1]);
  }
}

const openOnThreeSlides = (index = 0): FakePhotoSwipe => {
  const photoSwipe = new FakePhotoSwipe({
    dataSource: [{ src: 'a' }, { src: 'b' }, { src: 'c' }],
    index,
  });
  slideOnSpring(photoSwipe as unknown as PhotoSwipe, () => PANEL);
  photoSwipe.init();
  return photoSwipe;
};

const lastTransition = (photoSwipe: FakePhotoSwipe): Record<string, unknown> => {
  const call: unknown[] | undefined = photoSwipe.animations.startTransition.mock.calls.at(-1);
  return call?.[0] as Record<string, unknown>;
};

describe('slideOnSpring (#3032)', () => {
  beforeEach(() => {
    Object.assign(globalThis, { DOMMatrixReadOnly: TranslateMatrix });
  });

  afterEach(() => {
    Reflect.deleteProperty(globalThis, 'DOMMatrixReadOnly');
    document.body.replaceChildren();
  });

  it('slides the strip from the picture it showed to the next one, on the given spring', () => {
    const photoSwipe = openOnThreeSlides();

    photoSwipe.goTo(1);

    expect(photoSwipe.currIndex).toBe(1);
    expect(photoSwipe.container?.style.transform).toBe('translate3d(0px,0px,0)');
    expect(lastTransition(photoSwipe)).toMatchObject({
      target: photoSwipe.container,
      transform: `translate3d(${-FAKE_SLIDE_WIDTH}px,0px,0)`,
      easing: PANEL.easing,
      duration: PANEL.duration,
      isMainScroll: true,
    });
  });

  it('slides back the same way to the previous picture', () => {
    const photoSwipe = openOnThreeSlides(2);

    photoSwipe.goTo(1);

    expect(photoSwipe.container?.style.transform).toBe(
      `translate3d(${-2 * FAKE_SLIDE_WIDTH}px,0px,0)`,
    );
    expect(lastTransition(photoSwipe)).toMatchObject({
      transform: `translate3d(${-FAKE_SLIDE_WIDTH}px,0px,0)`,
    });
  });

  it('starts a click mid-slide from where the strip shows, not from where it was heading', () => {
    const photoSwipe = openOnThreeSlides();
    photoSwipe.goTo(1);
    const container = photoSwipe.container as HTMLElement;
    container.style.transform = 'translate3d(-37px,0px,0)';

    photoSwipe.goTo(2);

    expect(container.style.transform).toBe('translate3d(-37px,0px,0)');
    expect(lastTransition(photoSwipe)).toMatchObject({
      transform: `translate3d(${-2 * FAKE_SLIDE_WIDTH}px,0px,0)`,
    });
  });

  it('starts nothing at the end of the gallery, where the strip does not move', () => {
    const photoSwipe = openOnThreeSlides(2);

    photoSwipe.goTo(3);

    expect(photoSwipe.animations.startTransition).not.toHaveBeenCalled();
  });

  it('leaves the strip on the current picture when the slide is stopped before it began', () => {
    const photoSwipe = openOnThreeSlides();
    photoSwipe.goTo(1);
    const { onComplete } = lastTransition(photoSwipe) as { onComplete: () => void };

    onComplete();

    expect(photoSwipe.container?.style.transform).toBe(`translate3d(${-FAKE_SLIDE_WIDTH}px,0px,0)`);
  });
});
