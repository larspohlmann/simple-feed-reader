import type PhotoSwipe from 'photoswipe';

export interface SlidePlace {
  readonly current: number;
  readonly total: number;
}

export interface PositionText {
  readonly text: string;
  readonly label: string;
}

export type PositionWording = (place: SlidePlace) => PositionText;

export function registerPositionElement(photoSwipe: PhotoSwipe, wording: PositionWording): void {
  photoSwipe.on('uiRegister', () => {
    photoSwipe.ui?.registerElement({
      name: 'position',
      className: 'app-lightbox-position',
      appendTo: 'bar',
      order: 5,
      onInit: (element) => {
        element.setAttribute('role', 'status');
        photoSwipe.on('change', () => showPlace(element, wording(placeIn(photoSwipe))));
      },
    });
  });
}

function placeIn(photoSwipe: PhotoSwipe): SlidePlace {
  return { current: photoSwipe.currIndex + 1, total: photoSwipe.getNumItems() };
}

function showPlace(element: HTMLElement, position: PositionText): void {
  element.textContent = position.text;
  element.setAttribute('aria-label', position.label);
}
