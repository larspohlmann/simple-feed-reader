import { DestroyRef, Injectable, inject } from '@angular/core';
import { ImageLightbox } from '../../../shared/lightbox/image-lightbox.service';
import {
  LightboxBytes,
  LightboxGallery,
  LightboxSession,
  LightboxSlide,
} from '../../../shared/lightbox/lightbox-slide';
import { LightboxMedium, PostMediaLightbox } from '../../../shared/lightbox/post-media-lightbox';
import { PhotoSwipeLoadFailedError } from '../../../shared/lightbox/photoswipe-loader';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { ImageRenditionDto } from '../../models';
import { StoredImages } from '../../../offline/images/stored-images.service';
import { DEFERRED_SRC_ATTRIBUTE } from '../../../offline/images/stored-image-source';
import { collectArticlePictures } from './article-pictures';
import { bodyPictureSlide, leadSlide, postMediumSlide } from './picture-slide';

interface ShownLead {
  readonly image: HTMLImageElement;
  readonly versions: readonly ImageRenditionDto[];
}

interface OpenGallery {
  readonly session: LightboxSession;
  readonly host: HTMLElement | null;
  readonly generation: number;
}

@Injectable()
export class ArticleLightbox extends PostMediaLightbox {
  private readonly lightbox = inject(ImageLightbox);
  private readonly imageProxy = inject(ImageProxyService);
  private readonly storedImages = inject(StoredImages);
  private lead: ShownLead | null = null;
  private host: HTMLElement | null = null;
  private open: OpenGallery | null = null;
  /** Bumped whenever the shown body or article changes; a re-render shows the same host again. */
  private generation = 0;
  private destroyed = false;

  constructor() {
    super();
    inject(DestroyRef).onDestroy(() => {
      this.destroyed = true;
      this.open?.session.close();
    });
  }

  showLead(image: HTMLImageElement | null, versions: readonly ImageRenditionDto[]): void {
    this.lead = image === null ? null : { image, versions };
  }

  showBody(host: HTMLElement): void {
    this.generation++;
    this.host = host;
  }

  forgetBody(host: HTMLElement): void {
    this.generation++;
    if (this.host === host) this.host = null;
    if (this.open?.host === host) this.closeOpen();
  }

  /** The view outlives its article, so a lead-only or post-media gallery would otherwise stay over the next one. */
  forgetArticle(): void {
    this.generation++;
    this.closeOpen();
  }

  /** False when the picture is in no gallery, so its click keeps its default. */
  openArticleAt(picture: HTMLImageElement): boolean {
    const host = this.host;
    const gallery = galleryAt(this.buildArticleSlides(host), picture);
    if (gallery === null) return false;
    void this.openGallery(gallery, host);
    return true;
  }

  async openPostMedia(
    images: readonly HTMLImageElement[],
    media: readonly LightboxMedium[],
    index: number,
  ): Promise<void> {
    const slides = images
      .slice(0, media.length)
      .map((image, position) => postMediumSlide(image, media[position], this.proxiedBytes(image)));
    const gallery = galleryAt(slides, images[index]);
    if (gallery === null) return;
    await this.openGallery(gallery, null);
  }

  /** PhotoSwipe's chunk fails to load offline; the click then opens nothing rather than crash. */
  private async openGallery(gallery: LightboxGallery, host: HTMLElement | null): Promise<void> {
    const generation = this.generation;
    const session = await this.lightbox.open(gallery).catch(nullWhenUnloaded);
    if (session !== null) this.keep({ session, host, generation });
  }

  private buildArticleSlides(host: HTMLElement | null): LightboxSlide[] {
    const columnWidth = host?.clientWidth ?? 0;
    const pictures = host === null ? [] : collectArticlePictures(host);
    return [
      ...this.buildLeadSlides(),
      ...pictures.map((image) =>
        bodyPictureSlide(image, {
          columnWidth,
          proxiedBytes: this.proxiedBytes(image),
        }),
      ),
    ];
  }

  private buildLeadSlides(): LightboxSlide[] {
    const lead = this.lead;
    if (lead === null || !lead.image.isConnected) return [];
    return [leadSlide(lead.image, lead.versions, this.proxiedBytes(lead.image))];
  }

  private proxiedBytes(image: HTMLImageElement): LightboxBytes | null {
    const storedUrl = image.getAttribute(DEFERRED_SRC_ATTRIBUTE);
    if (storedUrl !== null && this.showsStoredBytes(image, storedUrl)) {
      return () => this.storedImages.findBytes(storedUrl);
    }
    return this.imageProxy.isRecovered(image)
      ? () => this.imageProxy.fetchRecoveredBytes(image)
      : null;
  }

  /** A compressed copy shown offline stays on screen after reconnecting, while no longer offered. */
  private showsStoredBytes(image: HTMLImageElement, storedUrl: string): boolean {
    if (this.storedImages.isStored(storedUrl)) return true;
    return image.src.startsWith('blob:') && this.storedImages.holds(storedUrl);
  }

  private closeOpen(): void {
    this.open?.session.close();
    this.open = null;
  }

  private keep(opened: OpenGallery): void {
    if (this.destroyed || opened.generation !== this.generation) {
      opened.session.close();
      return;
    }
    this.open = opened;
    void opened.session.closed.then(() => {
      if (this.open === opened) this.open = null;
    });
  }
}

function nullWhenUnloaded(error: unknown): null {
  if (error instanceof PhotoSwipeLoadFailedError) return null;
  throw error;
}

function galleryAt(
  slides: readonly LightboxSlide[],
  picture: HTMLImageElement | undefined,
): LightboxGallery | null {
  const index = slides.findIndex((slide) => slide.origin === picture);
  return index === -1 ? null : { slides, index };
}
