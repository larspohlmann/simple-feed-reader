import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { LIGHTBOX_PICTURE } from '../../../shared/lightbox/lightbox-picture.directive';
import { canEnlarge, isLightboxPicture } from '../lightbox/article-pictures';

const OPENING_KEYS = new Set(['Enter', ' ']);
const MARKED_PICTURE = `img.${LIGHTBOX_PICTURE}`;

export class ArticleBodyPictures {
  private host: HTMLElement | null = null;
  private listening = new AbortController();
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
    for (const image of Array.from(host.querySelectorAll('img')).filter(canEnlarge)) {
      this.refreshMark(image);
      image.addEventListener('load', () => this.refreshMark(image), { signal });
      image.addEventListener('error', () => this.refreshMark(image), { signal });
    }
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
    this.quietLinks.forEach((tabindex, link) => restoreTabindex(link, tabindex));
    this.quietLinks.clear();
    this.lightbox.forgetBody(host);
  }

  private refreshMark(image: HTMLImageElement): void {
    if (isLightboxPicture(image)) {
      this.mark(image);
    } else {
      this.unmark(image);
    }
  }

  private mark(image: HTMLImageElement): void {
    image.classList.add(LIGHTBOX_PICTURE);
    image.setAttribute('tabindex', '0');
    image.setAttribute('role', 'button');
    image.setAttribute('aria-label', this.enlargeLabel());
    const link = image.closest<HTMLAnchorElement>('a[href]');
    if (link === null || this.quietLinks.has(link)) return;
    this.quietLinks.set(link, link.getAttribute('tabindex'));
    link.setAttribute('tabindex', '-1');
  }

  private unmark(image: HTMLImageElement): void {
    image.classList.remove(LIGHTBOX_PICTURE);
    image.removeAttribute('tabindex');
    image.removeAttribute('role');
    image.removeAttribute('aria-label');
    const link = image.closest<HTMLAnchorElement>('a[href]');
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
    if (target instanceof HTMLImageElement && target.classList.contains(LIGHTBOX_PICTURE)) {
      return target;
    }
    const link = target.closest<HTMLAnchorElement>('a[href]');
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
