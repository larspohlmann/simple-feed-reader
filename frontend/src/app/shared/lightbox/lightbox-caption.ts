import type PhotoSwipe from 'photoswipe';
import type { Padding, Point } from 'photoswipe';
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
const MAX_RESERVED_SHARE = 1 / 3;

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
  const room = new CaptionRoom(photoSwipe, captions);
  photoSwipe.options.paddingFn = (viewport, _slide, index) => room.reserveFor(index, viewport);
  photoSwipe.on('uiRegister', () => {
    photoSwipe.ui?.registerElement({
      name: 'caption',
      className: 'app-lightbox-caption',
      appendTo: 'root',
      onInit: (element) => {
        const position = new CaptionPosition(element, photoSwipe);
        photoSwipe.on('change', () => {
          fillCaption(element, captions(photoSwipe.currIndex));
          element.scrollTop = 0;
          position.measure();
        });
        element.addEventListener('scroll', () => markMoreBelow(element), { passive: true });
        element.addEventListener('wheel', (event) => keepWheelWhenScrolling(element, event), {
          passive: true,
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

function markMoreBelow(element: HTMLElement): void {
  const hiddenBelow = element.scrollHeight - element.clientHeight - element.scrollTop;
  element.classList.toggle('more-below', hiddenBelow >= 1);
}

function keepWheelWhenScrolling(element: HTMLElement, event: Event): void {
  if (element.scrollHeight > element.clientHeight) event.stopPropagation();
}

/** Fits each picture above its caption: a slide's caption is measured off-screen, once per width. */
class CaptionRoom {
  private readonly heights = new Map<string, number>();
  private measurer: HTMLElement | null = null;

  constructor(
    private readonly photoSwipe: PhotoSwipe,
    private readonly captions: CaptionSource,
  ) {}

  reserveFor(index: number, viewport: Point): Padding {
    const height = this.findHeight(index, viewport.x) ?? 0;
    const bottom = height <= viewport.y * MAX_RESERVED_SHARE ? height : 0;
    return { top: 0, right: 0, bottom, left: 0 };
  }

  private findHeight(index: number, viewportWidth: number): number | null {
    const key = `${index} ${viewportWidth}`;
    const known = this.heights.get(key);
    if (known !== undefined) return known;
    const measured = this.measure(index);
    if (measured !== null) this.heights.set(key, measured);
    return measured;
  }

  private measure(index: number): number | null {
    const root = this.photoSwipe.element;
    if (root === undefined) return null;
    const measurer = (this.measurer ??= createMeasurer(root));
    fillCaption(measurer, this.captions(index));
    return measurer.hasChildNodes() ? measurer.offsetHeight : 0;
  }
}

function createMeasurer(root: HTMLElement): HTMLElement {
  const measurer = document.createElement('div');
  measurer.className = 'app-lightbox-caption-measurer';
  measurer.setAttribute('aria-hidden', 'true');
  root.append(measurer);
  return measurer;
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
    markMoreBelow(this.element);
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
