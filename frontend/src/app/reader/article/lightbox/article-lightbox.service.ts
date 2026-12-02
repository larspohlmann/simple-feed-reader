import { DestroyRef, Injectable, inject } from '@angular/core';
import { ImageLightbox } from '../../../shared/lightbox/image-lightbox.service';
import {
  LightboxGallery,
  LightboxSession,
  LightboxSlide,
} from '../../../shared/lightbox/lightbox-slide';
import { LightboxMedium, PostMediaLightbox } from '../../../shared/lightbox/post-media-lightbox';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { isHttpUrl } from '../../../shared/url-host';
import { ImageRenditionDto } from '../../models';
import { collectArticlePictures } from './article-pictures';
import { bodyPictureSlide, leadSlide, postMediumSlide } from './picture-slide';

interface ShownLead {
  readonly image: HTMLImageElement;
  readonly versions: readonly ImageRenditionDto[];
}

interface OpenGallery {
  readonly session: LightboxSession;
  /** The body the gallery was built from; null for a post-media block, which outlives it. */
  readonly body: HTMLElement | null;
}

/** One per article view: its pictures open as one gallery, and close with the body they came from. */
@Injectable()
export class ArticleLightbox extends PostMediaLightbox {
  private readonly lightbox = inject(ImageLightbox);
  private readonly imageProxy = inject(ImageProxyService);
  private lead: ShownLead | null = null;
  private body: HTMLElement | null = null;
  private open: OpenGallery | null = null;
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
    this.body = host;
  }

  forgetBody(host: HTMLElement): void {
    if (this.body === host) this.body = null;
    if (this.open?.body !== host) return;
    this.open.session.close();
    this.open = null;
  }

  async openArticleAt(picture: HTMLImageElement): Promise<void> {
    const body = this.body;
    if (body === null) return;
    const gallery = galleryAt(this.buildArticleSlides(body), picture);
    if (gallery === null) return;
    this.keep({ session: await this.lightbox.open(gallery), body });
  }

  async openPostMedia(
    images: readonly HTMLImageElement[],
    media: readonly LightboxMedium[],
    index: number,
  ): Promise<void> {
    const slides = images
      .slice(0, media.length)
      .map((image, position) => postMediumSlide(image, media[position], this.proxiedBytes(image)));
    const gallery = galleryAt(slides.filter(isOpenable), images[index]);
    if (gallery === null) return;
    this.keep({ session: await this.lightbox.open(gallery), body: null });
  }

  private buildArticleSlides(body: HTMLElement): LightboxSlide[] {
    const columnWidth = body.clientWidth;
    const pictures = collectArticlePictures(body).map((image) =>
      bodyPictureSlide(image, { columnWidth, proxiedBytes: this.proxiedBytes(image) }),
    );
    return [...this.buildLeadSlides(), ...pictures].filter(isOpenable);
  }

  private buildLeadSlides(): LightboxSlide[] {
    const lead = this.lead;
    if (lead === null || !lead.image.isConnected) return [];
    return [leadSlide(lead.image, lead.versions, this.proxiedBytes(lead.image))];
  }

  private proxiedBytes(image: HTMLImageElement): Blob | null {
    return this.imageProxy.recoveredBytes(image);
  }

  /** A gallery that opened after its body or the view went is closed at once. */
  private keep(opened: OpenGallery): void {
    const stale = opened.body !== null && opened.body !== this.body;
    if (this.destroyed || stale) {
      opened.session.close();
      return;
    }
    this.open = opened;
  }
}

/** A proxied picture whose bytes are gone still shows a `blob:` URL the lightbox cannot open. */
function isOpenable(slide: LightboxSlide): boolean {
  return typeof slide.src !== 'string' || isHttpUrl(slide.src);
}

function galleryAt(
  slides: readonly LightboxSlide[],
  picture: HTMLImageElement | undefined,
): LightboxGallery | null {
  const index = slides.findIndex((slide) => slide.origin === picture);
  return index === -1 ? null : { slides, index };
}
