import { InjectionToken } from '@angular/core';
import type PhotoSwipe from 'photoswipe';

/** Injected so tests supply a fake, and so PhotoSwipe stays out of the initial bundle. */
export const PHOTOSWIPE_LOADER = new InjectionToken<() => Promise<typeof PhotoSwipe>>(
  'PHOTOSWIPE_LOADER',
  {
    providedIn: 'root',
    factory: () => () => import('photoswipe').then((module) => module.default),
  },
);

/** PhotoSwipe's chunk did not load, as offline; the one lightbox failure a click may swallow. */
export class PhotoSwipeLoadFailedError extends Error {
  constructor(cause: unknown) {
    super('PhotoSwipe failed to load', { cause });
    this.name = 'PhotoSwipeLoadFailedError';
  }
}
