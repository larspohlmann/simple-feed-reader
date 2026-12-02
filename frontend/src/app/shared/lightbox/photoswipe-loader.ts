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
