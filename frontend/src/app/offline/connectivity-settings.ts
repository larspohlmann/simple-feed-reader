import { effect, inject, untracked } from '@angular/core';
import { ConnectivityService } from './connectivity.service';
import { OfflineSettings } from './offline-settings.service';

/** Pushes the device's offline settings into `ConnectivityService`, which the HTTP interceptor
 *  injects and so must not reach `OfflineSettings` (and through it `AuthService`) itself. */
export function startConnectivitySettings(): void {
  const connectivity = inject(ConnectivityService);
  const settings = inject(OfflineSettings);
  effect(() => {
    const mode = settings.mode();
    const offlineAfterMs = settings.offlineAfterMs();
    untracked(() => connectivity.applySettings(mode, offlineAfterMs));
  });
}
