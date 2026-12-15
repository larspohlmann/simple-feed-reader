import { InjectionToken } from '@angular/core';

/** A plain reload: the service worker may answer it with the build it has cached. To get the
 *  build the server has now, use `AppUpdates.reloadOntoFreshFrontend()`. */
export const PAGE_RELOAD = new InjectionToken<() => void>('PAGE_RELOAD', {
  providedIn: 'root',
  factory: () => () => location.reload(),
});
