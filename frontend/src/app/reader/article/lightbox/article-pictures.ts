import { isInIsland } from '../article-content/article-islands';
import { FILL_CLASS } from '../decorators/reader-image-fit';

export const LIGHTBOX_PICTURE = 'lightbox-picture';

const IMAGE_FILE_PATH = /\.(?:jpe?g|png|webp|avif|gif)$/i;
const WEB_PROTOCOL = /^https?:$/;
/** A `blob:` source is the image proxy's own recovery; the lightbox opens it from the bytes. */
const OPENABLE_SOURCE = /^(?:https?|blob):/i;
const SLIDESHOW_SLIDE = '.reader-slideshow li img';

export function isImageFileLink(anchor: HTMLAnchorElement): boolean {
  const href = anchor.href;
  if (!URL.canParse(href)) return false;
  const url = new URL(href);
  return WEB_PROTOCOL.test(url.protocol) && IMAGE_FILE_PATH.test(url.pathname);
}

export function canEnlarge(image: HTMLImageElement): boolean {
  if (!hasOpenableSource(image) || isInIsland(image)) return false;
  const link = image.closest<HTMLAnchorElement>('a[href]');
  return link === null || isImageFileLink(link);
}

function hasOpenableSource(image: HTMLImageElement): boolean {
  return !!image.getAttribute('src')?.trim() && OPENABLE_SOURCE.test(image.src);
}

/** A loaded picture that was not marked to fill the column is an icon or a logo. */
export function isLightboxPicture(image: HTMLImageElement): boolean {
  if (!canEnlarge(image)) return false;
  return (
    image.matches(SLIDESHOW_SLIDE) ||
    !image.complete ||
    image.naturalWidth === 0 ||
    image.classList.contains(FILL_CLASS)
  );
}

export function collectArticlePictures(host: HTMLElement): HTMLImageElement[] {
  return Array.from(host.querySelectorAll('img')).filter(isLightboxPicture);
}
