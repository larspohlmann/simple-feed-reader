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

const REMEASURE_EVENTS = ['resize', 'loadComplete'] as const;
const HIDDEN: CaptionPlacement = { kind: 'hidden' };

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
        const position = new CaptionPosition(element, photoSwipe);
        photoSwipe.on('change', () => {
          fillCaption(element, captions(photoSwipe.currIndex));
          position.measure();
        });
        for (const event of REMEASURE_EVENTS) {
          photoSwipe.on(event, () => position.measure());
        }
        photoSwipe.on('zoomPanUpdate', () => position.place());
      },
    });
  });
}

function fillCaption(element: HTMLElement, caption: LightboxCaption | null): void {
  if (typeof caption === 'string') {
    element.textContent = caption;
    return;
  }
  element.replaceChildren(...(caption ?? []).map((node) => node.cloneNode(true)));
}

/** Measures the caption once per slide or size, so a pan or zoom frame only does geometry. */
class CaptionPosition {
  private captionHeight = 0;
  private shown: string | null = null;

  constructor(
    private readonly element: HTMLElement,
    private readonly photoSwipe: PhotoSwipe,
  ) {}

  measure(): void {
    if (this.photoSwipe.currSlide === undefined) return;
    // Measured unhidden: a hidden caption has no height, and would claim room it does not fit.
    this.element.classList.remove('hidden', 'overlay');
    this.captionHeight = this.element.offsetHeight;
    this.shown = null;
    this.place();
  }

  place(): void {
    const slide = this.photoSwipe.currSlide;
    if (slide === undefined) return;
    const placement = this.element.hasChildNodes()
      ? placeCaption({
          // From geometry, not the <img> rect: Safari appends the image only after decode().
          imageBottom: slide.pan.y + slide.height * slide.currZoomLevel,
          viewportHeight: window.innerHeight,
          captionHeight: this.captionHeight,
          zoomedPastFit: slide.currZoomLevel > slide.zoomLevels.initial,
        })
      : HIDDEN;
    const shown = placement.kind === 'below' ? `below ${placement.top}` : placement.kind;
    if (shown === this.shown) return;
    this.shown = shown;
    this.element.classList.toggle('overlay', placement.kind === 'overlay');
    this.element.classList.toggle('hidden', placement.kind === 'hidden');
    this.element.style.top = placement.kind === 'below' ? `${placement.top}px` : '';
  }
}
