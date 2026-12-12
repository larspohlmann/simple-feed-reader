import { Provider, Signal, computed, signal } from '@angular/core';
import { ConnectivityService } from '../app/offline/connectivity.service';
import { OfflineMode } from '../app/offline/offline-settings.service';

/** An online `ConnectivityService` without its probe, for specs that render a control it disables offline. */
export function provideConnectivityForTest(
  offline: Signal<boolean> = signal(false),
  mode: Signal<OfflineMode> = signal<OfflineMode>('automatic'),
): Provider[] {
  return [
    {
      provide: ConnectivityService,
      useValue: {
        offline,
        mode,
        unreachable: computed(() => offline() || mode() === 'on'),
        goOffline: jest.fn(),
        goOnline: jest.fn(),
        checkNow: jest.fn().mockResolvedValue(true),
      },
    },
  ];
}
