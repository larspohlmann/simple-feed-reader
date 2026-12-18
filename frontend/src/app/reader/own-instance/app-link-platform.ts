import { InjectionToken } from '@angular/core';

/** iPadOS reports a Mac user agent; only the touch points tell it from a Mac. */
export function isAppleMobile(device: Pick<Navigator, 'userAgent' | 'maxTouchPoints'>): boolean {
  return (
    /iPhone|iPad|iPod/.test(device.userAgent) ||
    (/Macintosh/.test(device.userAgent) && device.maxTouchPoints > 1)
  );
}

export function isAndroid(device: Pick<Navigator, 'userAgent'>): boolean {
  return /Android/.test(device.userAgent);
}

/** Whether a Mastodon app takes `/@user@host` links here; a browser would show an unknown account as missing. */
export const OPENS_PROFILES_IN_APP = new InjectionToken<boolean>('OPENS_PROFILES_IN_APP', {
  providedIn: 'root',
  factory: () => isAppleMobile(navigator),
});
