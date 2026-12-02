export const LIGHTBOX_PICTURE = 'lightbox-picture';
export const ENLARGEABLE_ROLE = 'button';
export const ENLARGEABLE_TABINDEX = '0';

/** The marks `LightboxPictureDirective` binds, for a picture no template renders. */
export function markEnlargeable(image: HTMLImageElement, label: string): void {
  image.classList.add(LIGHTBOX_PICTURE);
  image.setAttribute('tabindex', ENLARGEABLE_TABINDEX);
  image.setAttribute('role', ENLARGEABLE_ROLE);
  image.setAttribute('aria-label', label);
}

export function unmarkEnlargeable(image: HTMLImageElement): void {
  image.classList.remove(LIGHTBOX_PICTURE);
  image.removeAttribute('tabindex');
  image.removeAttribute('role');
  image.removeAttribute('aria-label');
}

export function isMarkedEnlargeable(element: Element): element is HTMLImageElement {
  return element instanceof HTMLImageElement && element.classList.contains(LIGHTBOX_PICTURE);
}
