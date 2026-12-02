import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { LIGHTBOX_PICTURE, isLightboxPicture } from '../lightbox/article-pictures';

const OPENING_KEYS = new Set(['Enter', ' ']);

export class ArticleBodyPictures {
  private host: HTMLElement | null = null;
  private readonly onClick = (event: MouseEvent): void => this.openFrom(event);
  private readonly onKeydown = (event: KeyboardEvent): void => {
    if (OPENING_KEYS.has(event.key)) this.openFrom(event);
  };

  constructor(
    private readonly lightbox: ArticleLightbox,
    private readonly enlargeLabel: () => string,
  ) {}

  mount(host: HTMLElement): void {
    this.release();
    this.host = host;
    this.lightbox.showBody(host);
    host.querySelectorAll('img').forEach((image) => this.markPicture(image));
    host.addEventListener('click', this.onClick);
    host.addEventListener('keydown', this.onKeydown);
  }

  release(): void {
    const host = this.host;
    if (host === null) return;
    this.host = null;
    host.removeEventListener('click', this.onClick);
    host.removeEventListener('keydown', this.onKeydown);
    this.lightbox.forgetBody(host);
  }

  private markPicture(image: HTMLImageElement): void {
    if (!isLightboxPicture(image)) return;
    image.classList.add(LIGHTBOX_PICTURE);
    image.setAttribute('tabindex', '0');
    image.setAttribute('role', 'button');
    image.setAttribute('aria-label', this.enlargeLabel());
    if (!image.complete) {
      image.addEventListener('load', () => unmarkSmallPicture(image), { once: true });
    }
  }

  private openFrom(event: Event): void {
    const image = event.target;
    if (!(image instanceof HTMLImageElement) || !image.classList.contains(LIGHTBOX_PICTURE)) {
      return;
    }
    event.preventDefault();
    void this.lightbox.openArticleAt(image);
  }
}

function unmarkSmallPicture(image: HTMLImageElement): void {
  if (isLightboxPicture(image)) return;
  image.classList.remove(LIGHTBOX_PICTURE);
  image.removeAttribute('tabindex');
  image.removeAttribute('role');
  image.removeAttribute('aria-label');
}
