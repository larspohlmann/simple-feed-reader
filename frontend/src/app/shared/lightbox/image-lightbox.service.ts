import { inject, Injectable, NgZone } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import type PhotoSwipe from 'photoswipe';
import type { PhotoSwipeOptions, SlideData } from 'photoswipe';
import { registerCaptionElement } from './lightbox-caption';
import { registerPositionElement, SlidePlace } from './lightbox-position';
import { LightboxGallery, LightboxSession, LightboxSlide } from './lightbox-slide';
import { slideOnSpring, SpringMotion } from './lightbox-slide-motion';
import { PHOTOSWIPE_LOADER, PhotoSwipeLoadFailedError } from './photoswipe-loader';
import { isHttpUrl } from '../url-host';

type OpenableSlide = Omit<LightboxSlide, 'src'> & { readonly src: string | Blob };

interface OpenableGallery {
  readonly slides: readonly OpenableSlide[];
  readonly index: number;
}

interface OpenLightbox {
  readonly photoSwipe: PhotoSwipe;
  readonly gallery: OpenableGallery;
  readonly dataSource: SlideData[];
  readonly objectUrls: readonly string[];
  readonly correctedSlides: Set<number>;
}

@Injectable({ providedIn: 'root' })
export class ImageLightbox {
  private readonly loader = inject(PHOTOSWIPE_LOADER);
  private readonly transloco = inject(TranslocoService);
  private readonly zone = inject(NgZone);
  private photoSwipeClass: Promise<typeof PhotoSwipe> | null = null;
  private current: PhotoSwipe | null = null;

  /** Opens the slides with a web source; null when the clicked slide has none. */
  async open(gallery: LightboxGallery): Promise<LightboxSession | null> {
    const openable = await openableGallery(gallery);
    if (openable === null) return null;
    const PhotoSwipeClass = await this.loadPhotoSwipe();
    return this.zone.runOutsideAngular(() => this.start(PhotoSwipeClass, openable));
  }

  private start(PhotoSwipeClass: typeof PhotoSwipe, gallery: OpenableGallery): LightboxSession {
    const objectUrls: string[] = [];
    const dataSource = gallery.slides.map((slide) => toSlideData(slide, objectUrls));
    const photoSwipe = new PhotoSwipeClass(this.buildOptions(gallery, dataSource));
    const lightbox = {
      photoSwipe,
      gallery,
      dataSource,
      objectUrls,
      correctedSlides: new Set<number>(),
    };
    this.supersede(photoSwipe);
    this.registerElements(lightbox);
    this.correctPlaceholderSizes(lightbox);
    photoSwipe.on('destroy', () => this.release(lightbox));
    this.springZooms(photoSwipe);
    slideOnSpring(photoSwipe, () => spring('spring-panel'));
    const closed = new Promise<void>((resolve) => photoSwipe.on('destroy', () => resolve()));
    photoSwipe.init();
    return { close: () => this.closeIfCurrent(photoSwipe), closed };
  }

  private loadPhotoSwipe(): Promise<typeof PhotoSwipe> {
    this.photoSwipeClass ??= this.loader().catch((error: unknown) => {
      this.photoSwipeClass = null;
      throw new PhotoSwipeLoadFailedError(error);
    });
    return this.photoSwipeClass;
  }

  private supersede(photoSwipe: PhotoSwipe): void {
    const previous = this.current;
    this.current = photoSwipe;
    previous?.close();
  }

  private closeIfCurrent(photoSwipe: PhotoSwipe): void {
    if (this.current === photoSwipe) {
      this.zone.runOutsideAngular(() => photoSwipe.close());
    }
  }

  private buildOptions(gallery: OpenableGallery, dataSource: SlideData[]): PhotoSwipeOptions {
    return {
      dataSource,
      index: gallery.index,
      loop: false,
      counter: false,
      wheelToZoom: true,
      returnFocus: false,
      bgOpacity: 1,
      mainClass: 'app-lightbox',
      closeTitle: this.transloco.translate('common.close'),
      zoomTitle: this.label('zoom'),
      arrowPrevTitle: this.label('previous'),
      arrowNextTitle: this.label('next'),
      errorMsg: this.label('loadFailed'),
      arrowPrevSVG: symbol('chevron_left'),
      arrowNextSVG: symbol('chevron_right'),
      closeSVG: symbol('close'),
      zoomSVG: symbol('zoom_in'),
      zoomAnimationDuration: spring('spring').duration,
    };
  }

  /** One easing serves opening, zooming and closing; only the zoom between them springs. */
  private springZooms(photoSwipe: PhotoSwipe): void {
    photoSwipe.on(
      'openingAnimationEnd',
      () => (photoSwipe.options.easing = spring('spring').easing),
    );
    photoSwipe.on('close', () => (photoSwipe.options.easing = PHOTOSWIPE_EASING));
  }

  private registerElements({ photoSwipe, gallery }: OpenLightbox): void {
    registerPositionElement(photoSwipe, (place: SlidePlace) => ({
      text: this.transloco.translate('lightbox.position', place),
      label: this.transloco.translate('lightbox.positionLabel', place),
    }));
    registerCaptionElement(photoSwipe, (index) => gallery.slides[index]?.caption ?? null);
  }

  private correctPlaceholderSizes(lightbox: OpenLightbox): void {
    const { photoSwipe } = lightbox;
    photoSwipe.on('loadComplete', ({ content }) =>
      this.correctSize(lightbox, content.index, content.element),
    );
    // A slide PhotoSwipe preloaded before it had one fires no loadComplete when it becomes current.
    photoSwipe.on('change', () => {
      const slide = photoSwipe.currSlide;
      if (slide !== undefined) {
        this.correctSize(lightbox, slide.index, slide.content.element);
      }
    });
  }

  private correctSize(lightbox: OpenLightbox, index: number, image: HTMLElement | undefined): void {
    const { photoSwipe, gallery, dataSource, correctedSlides } = lightbox;
    const slide = gallery.slides[index];
    if (slide?.sizeKnown !== false || correctedSlides.has(index)) {
      return;
    }
    if (!(image instanceof HTMLImageElement) || image.naturalWidth === 0) {
      return;
    }
    correctedSlides.add(index);
    dataSource[index] = { ...dataSource[index], ...loadedSize(slide, image) };
    // A cached image reports its load inside Slide.append(); refreshing there re-attaches the old slide.
    queueMicrotask(() => {
      if (!photoSwipe.isDestroying) photoSwipe.refreshSlideContent(index);
    });
  }

  private release({ photoSwipe, gallery, objectUrls }: OpenLightbox): void {
    objectUrls.forEach((url) => URL.revokeObjectURL(url));
    if (this.current !== photoSwipe) {
      return;
    }
    this.current = null;
    gallery.slides[gallery.index]?.origin?.focus({ preventScroll: true });
  }

  private label(key: string): string {
    return this.transloco.translate(`lightbox.${key}`);
  }
}

async function openableGallery(gallery: LightboxGallery): Promise<OpenableGallery | null> {
  const resolved = await Promise.all(gallery.slides.map(withWebSource));
  const clicked = resolved[gallery.index];
  if (!clicked) return null;
  const slides = resolved.filter((slide) => slide !== null);
  return { slides, index: slides.indexOf(clicked) };
}

async function withWebSource(slide: LightboxSlide): Promise<OpenableSlide | null> {
  const { src } = slide;
  if (typeof src === 'string') return isHttpUrl(src) ? { ...slide, src } : null;
  const bytes = await src();
  return bytes === null ? null : { ...slide, src: bytes };
}

function toSlideData(slide: OpenableSlide, objectUrls: string[]): SlideData {
  return {
    src: resolveSourceUrl(slide.src, objectUrls),
    ...(slide.srcset === null ? {} : { srcset: slide.srcset }),
    width: slide.width,
    height: slide.height,
    alt: slide.alt,
  };
}

function resolveSourceUrl(source: string | Blob, objectUrls: string[]): string {
  if (typeof source === 'string') {
    return source;
  }
  const objectUrl = URL.createObjectURL(source);
  objectUrls.push(objectUrl);
  return objectUrl;
}

function loadedSize(
  slide: OpenableSlide,
  image: HTMLImageElement,
): Pick<SlideData, 'width' | 'height'> {
  if (slide.srcset === null) {
    return { width: image.naturalWidth, height: image.naturalHeight };
  }
  return {
    width: slide.width,
    height: Math.round((slide.width * image.naturalHeight) / image.naturalWidth),
  };
}

function symbol(name: string): string {
  return `<span class="material-symbols-outlined" aria-hidden="true">${name}</span>`;
}

/** PhotoSwipe's default, kept for closing: exits don't spring (#2934). */
const PHOTOSWIPE_EASING = 'cubic-bezier(.4,0,.22,1)';

function spring(token: 'spring' | 'spring-panel'): SpringMotion {
  const root = getComputedStyle(document.documentElement);
  return {
    easing: root.getPropertyValue(`--${token}`).trim(),
    duration: parseFloat(root.getPropertyValue(`--${token}-duration`)) * 1000,
  };
}
