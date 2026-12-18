import type PhotoSwipe from 'photoswipe';
import {
  FAKE_SLIDE_WIDTH,
  FakePhotoSwipe,
  restoreDomMatrix,
  stubDomMatrix,
} from '../../../testing/fake-photoswipe';
import { slideOnSpring } from './lightbox-slide-motion';

const PANEL = { easing: 'linear(0, 1.027, 1)', duration: 320 };

const openOnThreeSlides = (index = 0): FakePhotoSwipe => {
  const photoSwipe = new FakePhotoSwipe({
    dataSource: [{ src: 'a' }, { src: 'b' }, { src: 'c' }],
    index,
  });
  slideOnSpring(photoSwipe as unknown as PhotoSwipe, () => PANEL);
  photoSwipe.init();
  return photoSwipe;
};

const at = (x: number): string => `translate3d(${x}px,0px,0)`;

describe('slideOnSpring (#3032)', () => {
  beforeEach(() => stubDomMatrix());

  afterEach(() => {
    restoreDomMatrix();
    document.body.replaceChildren();
  });

  it('slides the strip from the picture it showed to the next one, on the given spring', () => {
    const photoSwipe = openOnThreeSlides();

    photoSwipe.goTo(1);

    expect(photoSwipe.currIndex).toBe(1);
    expect(photoSwipe.container?.style.transform).toBe(at(0));
    expect(photoSwipe.animations.startTransition.mock.lastCall?.[0]).toMatchObject({
      target: photoSwipe.container,
      transform: at(-FAKE_SLIDE_WIDTH),
      easing: PANEL.easing,
      duration: PANEL.duration,
      isMainScroll: true,
    });
  });

  it('slides back the same way to the previous picture', () => {
    const photoSwipe = openOnThreeSlides(2);

    photoSwipe.goTo(1);

    expect(photoSwipe.container?.style.transform).toBe(at(-2 * FAKE_SLIDE_WIDTH));
    expect(photoSwipe.animations.startTransition.mock.lastCall?.[0]).toMatchObject({
      transform: at(-FAKE_SLIDE_WIDTH),
    });
  });

  it('starts a click mid-slide from where the strip shows, not from where it was heading', () => {
    const photoSwipe = openOnThreeSlides();
    photoSwipe.goTo(1);
    const container = photoSwipe.container as HTMLElement;
    container.style.transform = at(-37);

    photoSwipe.goTo(2);

    expect(container.style.transform).toBe(at(-37));
    expect(photoSwipe.animations.startTransition.mock.lastCall?.[0]).toMatchObject({
      transform: at(-2 * FAKE_SLIDE_WIDTH),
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

    photoSwipe.animations.startTransition.mock.lastCall?.[0].onComplete?.();

    expect(photoSwipe.container?.style.transform).toBe(at(-FAKE_SLIDE_WIDTH));
  });
});
