import { isInIsland } from '../article-content/article-islands';
import { FILL_CLASS } from '../decorators/reader-image-fit';
import { isHttpUrl, parseHttpUrl } from '../../../shared/url-host';

const IMAGE_FILE_PATH = /\.(?:jpe?g|png|webp|avif|gif)$/i;
/** A `blob:` source is the image proxy's own recovery; the lightbox opens it from the bytes. */
const PROXY_RECOVERY = 'blob:';
const SLIDESHOW_SLIDE = '.reader-slideshow li img';

export function isImageFileLink(anchor: HTMLAnchorElement): boolean {
  const url = parseHttpUrl(anchor.href);
  return url !== null && IMAGE_FILE_PATH.test(url.pathname);
}

export function linkAround(element: Element): HTMLAnchorElement | null {
  return element.closest<HTMLAnchorElement>('a[href]');
}

export function canEnlarge(image: HTMLImageElement): boolean {
  if (!hasOpenableSource(image) || isInIsland(image)) return false;
  const link = linkAround(image);
  return link === null || isImageFileLink(link);
}

function hasOpenableSource(image: HTMLImageElement): boolean {
  if (!image.getAttribute('src')?.trim()) return false;
  return isHttpUrl(image.src) || image.src.startsWith(PROXY_RECOVERY);
}

export function isLightboxPicture(image: HTMLImageElement): boolean {
  return canEnlarge(image) && showsAsPicture(image);
}

/** A loaded picture that was not marked to fill the column is an icon or a logo. */
export function showsAsPicture(image: HTMLImageElement): boolean {
  if (!image.complete) return true;
  if (image.naturalWidth === 0) return false;
  return image.matches(SLIDESHOW_SLIDE) || image.classList.contains(FILL_CLASS);
}

export function collectArticlePictures(host: HTMLElement): HTMLImageElement[] {
  return Array.from(host.querySelectorAll('img')).filter(isLightboxPicture);
}
