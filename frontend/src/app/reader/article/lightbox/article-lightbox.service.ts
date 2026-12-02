import { DestroyRef, Injectable, inject } from '@angular/core';
import { ImageLightbox } from '../../../shared/lightbox/image-lightbox.service';
import {
  LightboxGallery,
  LightboxSession,
  LightboxSlide,
} from '../../../shared/lightbox/lightbox-slide';
import { LightboxMedium, PostMediaLightbox } from '../../../shared/lightbox/post-media-lightbox';
import { PhotoSwipeLoadFailedError } from '../../../shared/lightbox/photoswipe-loader';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { isHttpUrl } from '../../../shared/url-host';
import { ImageRenditionDto } from '../../models';
import { collectArticlePictures } from './article-pictures';
import { bodyPictureSlide, leadSlide, postMediumSlide } from './picture-slide';

interface ShownLead {
  readonly image: HTMLImageElement;
  readonly versions: readonly ImageRenditionDto[];
}

interface ShownBody {
  readonly host: HTMLElement;
}

interface OpenGallery {
  readonly session: LightboxSession;
  readonly body: ShownBody | null;
  readonly article: number;
}

@Injectable()
export class ArticleLightbox extends PostMediaLightbox {
  private readonly lightbox = inject(ImageLightbox);
  private readonly imageProxy = inject(ImageProxyService);
  private lead: ShownLead | null = null;
  private body: ShownBody | null = null;
  private open: OpenGallery | null = null;
  private article = 0;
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
    this.body = { host };
  }

  forgetBody(host: HTMLElement): void {
    if (this.body?.host === host) this.body = null;
    if (this.open?.body?.host !== host) return;
    this.open.session.close();
    this.open = null;
  }

  /** The view outlives its article, so a lead-only or post-media gallery would otherwise stay over the next one. */
  forgetArticle(): void {
    this.article++;
    this.open?.session.close();
    this.open = null;
  }

  /** False when the picture is in no gallery, so its click keeps its default. */
  openArticleAt(picture: HTMLImageElement): boolean {
    const body = this.body;
    const gallery = galleryAt(this.buildArticleSlides(body), picture);
    if (gallery === null) return false;
    void this.openGallery(gallery, body);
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
    const gallery = galleryAt(slides.filter(isOpenable), images[index]);
    if (gallery === null) return;
    await this.openGallery(gallery, null);
  }

  /** PhotoSwipe's chunk fails to load offline; the click then opens nothing rather than crash. */
  private async openGallery(gallery: LightboxGallery, body: ShownBody | null): Promise<void> {
    const article = this.article;
    const session = await this.lightbox.open(gallery).catch(nullWhenUnloaded);
    if (session !== null) this.keep({ session, body, article });
  }

  private buildArticleSlides(body: ShownBody | null): LightboxSlide[] {
    if (body === null) return this.buildLeadSlides().filter(isOpenable);
    const columnWidth = body.host.clientWidth;
    const pictures = collectArticlePictures(body.host).map((image) =>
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

  /** A re-render shows the same host again, so only the render's own token proves a gallery current. */
  private keep(opened: OpenGallery): void {
    const stale =
      opened.article !== this.article || (opened.body !== null && opened.body !== this.body);
    if (this.destroyed || stale) {
      opened.session.close();
      return;
    }
    this.open = opened;
  }
}

function nullWhenUnloaded(error: unknown): null {
  if (error instanceof PhotoSwipeLoadFailedError) return null;
  throw error;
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
