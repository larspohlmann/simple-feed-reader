import type PhotoSwipe from 'photoswipe';
import { FakePhotoSwipe } from '../../../testing/fake-photoswipe';
import { registerPositionElement } from './lightbox-position';

describe('registerPositionElement', () => {
  const openGalleryOf = (total: number): FakePhotoSwipe => {
    const photoSwipe = new FakePhotoSwipe({
      dataSource: Array.from({ length: total }, () => ({})),
      index: 0,
    });
    registerPositionElement(photoSwipe as unknown as PhotoSwipe, ({ current, total: count }) => ({
      text: `${current}/${count}`,
      label: `#${current} of ${count}`,
    }));
    photoSwipe.init();
    return photoSwipe;
  };

  afterEach(() => {
    document.body.replaceChildren();
  });

  it('sits in the bar at the stock counter slot', () => {
    const photoSwipe = openGalleryOf(3);

    expect(photoSwipe.registered[0]).toMatchObject({
      name: 'position',
      className: 'app-lightbox-position',
      appendTo: 'bar',
      order: 5,
    });
  });

  it('shows the opening place counted from one', () => {
    const position = openGalleryOf(3).uiElement('position');

    expect(position.textContent).toBe('1/3');
    expect(position.getAttribute('aria-label')).toBe('#1 of 3');
    expect(position.getAttribute('role')).toBe('status');
  });

  it('follows the slide that becomes current', () => {
    const photoSwipe = openGalleryOf(3);

    photoSwipe.currIndex = 2;
    photoSwipe.dispatch('change');

    expect(photoSwipe.uiElement('position').textContent).toBe('3/3');
    expect(photoSwipe.uiElement('position').getAttribute('aria-label')).toBe('#3 of 3');
  });
});
