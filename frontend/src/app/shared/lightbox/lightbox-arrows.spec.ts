import type PhotoSwipe from 'photoswipe';
import { FakePhotoSwipe, FakeSlide } from '../../../testing/fake-photoswipe';
import { keepArrowsOnPictureMiddle } from './lightbox-arrows';

describe('keepArrowsOnPictureMiddle', () => {
  const slideWithRoom = (height: number): FakeSlide => ({
    index: 0,
    pan: { x: 0, y: 0 },
    height: 400,
    panAreaSize: { x: 400, y: height },
    currZoomLevel: 1,
    zoomLevels: { initial: 1 },
    content: { element: undefined },
  });

  const openWithRoom = (height: number): FakePhotoSwipe => {
    const photoSwipe = new FakePhotoSwipe({ dataSource: [{}, {}] });
    photoSwipe.currSlide = slideWithRoom(height);
    keepArrowsOnPictureMiddle(photoSwipe as unknown as PhotoSwipe);
    photoSwipe.init();
    return photoSwipe;
  };

  const pictureMiddle = (photoSwipe: FakePhotoSwipe) =>
    photoSwipe.element?.style.getPropertyValue('--lightbox-picture-middle');

  afterEach(() => {
    document.body.replaceChildren();
  });

  it('takes the middle of the room the caption leaves the picture', () => {
    expect(pictureMiddle(openWithRoom(600))).toBe('300px');
  });

  it.each(['change', 'resize'])('follows the current slide on %s', (event) => {
    const photoSwipe = openWithRoom(600);

    photoSwipe.currSlide = slideWithRoom(800);
    photoSwipe.dispatch(event);

    expect(pictureMiddle(photoSwipe)).toBe('400px');
  });
});
