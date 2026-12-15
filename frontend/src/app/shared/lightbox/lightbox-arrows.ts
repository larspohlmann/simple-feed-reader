import type PhotoSwipe from 'photoswipe';

const PLACING_EVENTS = ['change', 'resize'] as const;

/** A caption takes its room from the picture's bottom, so the picture's middle is not the viewport's. */
export function keepArrowsOnPictureMiddle(photoSwipe: PhotoSwipe): void {
  for (const event of PLACING_EVENTS) {
    photoSwipe.on(event, () => placeArrows(photoSwipe));
  }
}

function placeArrows({ element, currSlide }: PhotoSwipe): void {
  if (element === undefined || currSlide === undefined) return;
  element.style.setProperty('--lightbox-picture-middle', `${currSlide.panAreaSize.y / 2}px`);
}
