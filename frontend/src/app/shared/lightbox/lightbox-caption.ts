import type PhotoSwipe from 'photoswipe';
import { LightboxCaption } from './lightbox-slide';

export interface CaptionView {
  readonly imageBottom: number;
  readonly viewportHeight: number;
  readonly captionHeight: number;
  readonly zoomedPastFit: boolean;
}

export type CaptionPlacement =
  | { readonly kind: 'below'; readonly top: number }
  | { readonly kind: 'overlay' }
  | { readonly kind: 'hidden' };

export type CaptionSource = (index: number) => LightboxCaption | null;

const REPOSITION_EVENTS = ['zoomPanUpdate', 'resize', 'loadComplete'] as const;

export function placeCaption(view: CaptionView): CaptionPlacement {
  if (view.zoomedPastFit) {
    return { kind: 'hidden' };
  }
  if (view.imageBottom + view.captionHeight > view.viewportHeight) {
    return { kind: 'overlay' };
  }
  return { kind: 'below', top: view.imageBottom };
}

export function registerCaptionElement(photoSwipe: PhotoSwipe, captions: CaptionSource): void {
  photoSwipe.on('uiRegister', () => {
    photoSwipe.ui?.registerElement({
      name: 'caption',
      className: 'app-lightbox-caption',
      appendTo: 'root',
      onInit: (element) => {
        photoSwipe.on('change', () => {
          fillCaption(element, captions(photoSwipe.currIndex));
          positionCaption(element, photoSwipe);
        });
        for (const event of REPOSITION_EVENTS) {
          photoSwipe.on(event, () => positionCaption(element, photoSwipe));
        }
      },
    });
  });
}

function fillCaption(element: HTMLElement, caption: LightboxCaption | null): void {
  if (typeof caption === 'string') {
    element.textContent = caption;
    return;
  }
  element.replaceChildren(...(caption === null ? [] : [caption.cloneNode(true)]));
}

function positionCaption(element: HTMLElement, photoSwipe: PhotoSwipe): void {
  const slide = photoSwipe.currSlide;
  if (slide === undefined) {
    return;
  }
  // Measured unhidden: a hidden caption has no height, and would claim room it does not fit.
  element.classList.remove('hidden', 'overlay');
  const placement = placeCaption({
    // From geometry, not the <img> rect: Safari appends the image only after decode().
    imageBottom: slide.pan.y + slide.height * slide.currZoomLevel,
    viewportHeight: window.innerHeight,
    captionHeight: element.offsetHeight,
    zoomedPastFit: slide.currZoomLevel > slide.zoomLevels.initial,
  });
  element.classList.toggle('overlay', placement.kind === 'overlay');
  element.classList.toggle('hidden', placement.kind === 'hidden' || !element.hasChildNodes());
  element.style.top = placement.kind === 'below' ? `${placement.top}px` : '';
}
