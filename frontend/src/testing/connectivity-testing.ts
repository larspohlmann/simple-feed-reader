import { Provider, Signal, signal } from '@angular/core';
import { ConnectivityService } from '../app/offline/connectivity.service';

/** An online `ConnectivityService` without its probe, for specs that render a control it disables offline. */
export function provideConnectivityForTest(offline: Signal<boolean> = signal(false)): Provider[] {
  return [{ provide: ConnectivityService, useValue: { offline, goOffline: () => undefined } }];
}
