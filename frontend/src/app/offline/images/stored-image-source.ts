import { Signal, computed, inject, resource } from '@angular/core';
import { StoredImages } from './stored-images.service';

/** An image's stored remote url; in body HTML it stands in for `src`, so nothing is requested before the device copy shows. */
export const DEFERRED_SRC_ATTRIBUTE = 'data-stored-src';

interface ShownObjectUrl {
  readonly url: string;
  readonly objectUrl: string | null;
}

/** The url to show for an image: the device copy's object URL when stored, null while it resolves, else the url itself. */
export function storedImageSource(source: Signal<string | null>): Signal<string | null> {
  const storedImages = inject(StoredImages);
  const storedUrl = computed(() => {
    const url = source();
    return url !== null && storedImages.isStored(url) ? url : undefined;
  });
  const shown = resource({
    params: storedUrl,
    loader: async ({ params: url }): Promise<ShownObjectUrl> => ({
      url,
      objectUrl: await storedImages.findObjectUrl(url),
    }),
  });
  return computed(() => {
    const url = source();
    if (url === null || url !== storedUrl()) return url;
    const loaded = shown.hasValue() ? shown.value() : undefined;
    if (loaded?.url !== url) return null;
    return loaded.objectUrl ?? url;
  });
}

export function deferStoredImages(html: string, storedUrls: ReadonlySet<string>): string {
  if (!mentionsAny(html, storedUrls)) return html;
  const parsed = new DOMParser().parseFromString(html, 'text/html');
  const deferred = Array.from(parsed.querySelectorAll('img[src]')).filter((image) =>
    storedUrls.has(image.getAttribute('src') ?? ''),
  );
  if (deferred.length === 0) return html;
  for (const image of deferred) {
    image.setAttribute(DEFERRED_SRC_ATTRIBUTE, image.getAttribute('src') ?? '');
    image.removeAttribute('src');
  }
  return parsed.body.innerHTML;
}

function mentionsAny(html: string, urls: ReadonlySet<string>): boolean {
  for (const url of urls) {
    if (html.includes(url) || html.includes(url.replaceAll('&', '&amp;'))) return true;
  }
  return false;
}
