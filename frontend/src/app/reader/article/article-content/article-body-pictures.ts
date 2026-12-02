import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import {
  LIGHTBOX_PICTURE,
  isMarkedEnlargeable,
  markEnlargeable,
  unmarkEnlargeable,
} from '../../../shared/lightbox/enlargeable-picture';
import { canEnlarge, linkAround, showsAsPicture } from '../lightbox/article-pictures';

const OPENING_KEYS = new Set(['Enter', ' ']);
const MARKED_PICTURE = `img.${LIGHTBOX_PICTURE}`;

export class ArticleBodyPictures {
  private host: HTMLElement | null = null;
  private listening = new AbortController();
  /** The pictures that could enlarge when the body rendered; each load or error re-decides its mark. */
  private readonly candidates = new Set<HTMLImageElement>();
  /** Image-file links taken out of the tab order, with the tabindex each had before. */
  private readonly quietLinks = new Map<HTMLAnchorElement, string | null>();

  constructor(
    private readonly lightbox: ArticleLightbox,
    private readonly enlargeLabel: () => string,
  ) {}

  mount(host: HTMLElement): void {
    this.release();
    this.host = host;
    this.listening = new AbortController();
    const { signal } = this.listening;
    this.lightbox.showBody(host);
    for (const image of Array.from(host.querySelectorAll('img'))) {
      if (!canEnlarge(image)) continue;
      this.candidates.add(image);
      this.refreshMark(image);
    }
    const refresh = (event: Event) => this.refreshAfterTarget(event, signal);
    host.addEventListener('load', refresh, { capture: true, signal });
    host.addEventListener('error', refresh, { capture: true, signal });
    host.addEventListener('click', (event) => this.openFrom(event), { signal });
    host.addEventListener(
      'keydown',
      (event) => {
        if (OPENING_KEYS.has(event.key)) this.openFrom(event);
      },
      { signal },
    );
  }

  release(): void {
    const host = this.host;
    if (host === null) return;
    this.host = null;
    this.listening.abort();
    this.candidates.clear();
    this.quietLinks.forEach((tabindex, link) => restoreTabindex(link, tabindex));
    this.quietLinks.clear();
    this.lightbox.forgetBody(host);
  }

  /** Capture runs before the image's own listeners, and `reader-image-fit` decides its fill in one. */
  private refreshAfterTarget(event: Event, signal: AbortSignal): void {
    const image = event.target;
    if (!(image instanceof HTMLImageElement) || !this.candidates.has(image)) return;
    image.addEventListener(event.type, () => this.refreshMark(image), { once: true, signal });
  }

  private refreshMark(image: HTMLImageElement): void {
    if (showsAsPicture(image, this.host?.clientWidth ?? 0)) {
      this.mark(image);
    } else {
      this.unmark(image);
    }
  }

  private mark(image: HTMLImageElement): void {
    markEnlargeable(image, this.enlargeLabel());
    const link = linkAround(image);
    if (link === null || this.quietLinks.has(link)) return;
    this.quietLinks.set(link, link.getAttribute('tabindex'));
    link.setAttribute('tabindex', '-1');
  }

  private unmark(image: HTMLImageElement): void {
    unmarkEnlargeable(image);
    const link = linkAround(image);
    if (link === null || !this.quietLinks.has(link) || link.querySelector(MARKED_PICTURE)) return;
    restoreTabindex(link, this.quietLinks.get(link) ?? null);
    this.quietLinks.delete(link);
  }

  private openFrom(event: Event): void {
    const picture = this.findPicture(event.target);
    if (picture === null || !this.lightbox.openArticleAt(picture)) return;
    event.preventDefault();
  }

  private findPicture(target: EventTarget | null): HTMLImageElement | null {
    if (!(target instanceof Element)) return null;
    if (isMarkedEnlargeable(target)) return target;
    const link = linkAround(target);
    if (link === null || !this.quietLinks.has(link)) return null;
    return link.querySelector<HTMLImageElement>(MARKED_PICTURE);
  }
}

function restoreTabindex(link: HTMLAnchorElement, tabindex: string | null): void {
  if (tabindex === null) {
    link.removeAttribute('tabindex');
  } else {
    link.setAttribute('tabindex', tabindex);
  }
}
