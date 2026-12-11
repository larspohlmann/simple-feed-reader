import { HttpBackend, HttpEventType, HttpRequest } from '@angular/common/http';
import { DestroyRef, Injectable, Signal, inject, signal } from '@angular/core';
import { filter, timeout } from 'rxjs';
import { API_BASE_URL } from '../core/api';

export const OFFLINE_AFTER_MS = 60_000;
export const PROBE_EVERY_MS = 5_000;
export const PROBE_WHILE_OFFLINE_MS = 10_000;
export const PROBE_TIMEOUT_MS = 5_000;
export const STALL_AFTER_MS = 10_000;

@Injectable({ providedIn: 'root' })
export class ConnectivityService {
  private readonly backend = inject(HttpBackend);
  private readonly probeUrl = `${inject(API_BASE_URL)}/api/health`;
  private readonly failing = signal(false);
  private readonly offlineState = signal(false);
  private offlineTimer: ReturnType<typeof setTimeout> | null = null;
  private probeTimer: ReturnType<typeof setTimeout> | null = null;
  private probeInFlight = false;

  readonly offline: Signal<boolean> = this.offlineState.asReadonly();
  readonly unreachable: Signal<boolean> = this.failing.asReadonly();

  constructor() {
    const onOffline = (): void => this.noteFailure();
    const onOnline = (): void => {
      if (this.failing()) {
        this.probeNow();
      }
    };
    window.addEventListener('offline', onOffline);
    window.addEventListener('online', onOnline);
    inject(DestroyRef).onDestroy(() => {
      window.removeEventListener('offline', onOffline);
      window.removeEventListener('online', onOnline);
      this.clearTimers();
    });
  }

  noteFailure(): void {
    if (this.failing()) {
      return;
    }
    this.failing.set(true);
    this.offlineTimer = setTimeout(() => this.offlineState.set(true), OFFLINE_AFTER_MS);
    this.scheduleProbe();
  }

  noteSuccess(): void {
    this.clearTimers();
    this.failing.set(false);
    this.offlineState.set(false);
  }

  goOffline(): void {
    this.clearTimers();
    this.failing.set(true);
    this.offlineState.set(true);
    if (!this.probeInFlight) {
      this.scheduleProbe();
    }
  }

  private clearTimers(): void {
    this.clearOfflineTimer();
    this.clearProbeTimer();
  }

  private clearOfflineTimer(): void {
    if (this.offlineTimer === null) return;
    clearTimeout(this.offlineTimer);
    this.offlineTimer = null;
  }

  private clearProbeTimer(): void {
    if (this.probeTimer === null) return;
    clearTimeout(this.probeTimer);
    this.probeTimer = null;
  }

  private scheduleProbe(): void {
    this.clearProbeTimer();
    const delay = this.offlineState() ? PROBE_WHILE_OFFLINE_MS : PROBE_EVERY_MS;
    this.probeTimer = setTimeout(() => this.probeNow(), delay);
  }

  private probeNow(): void {
    if (this.probeInFlight) {
      return;
    }
    this.clearProbeTimer();
    this.probeInFlight = true;
    this.backend
      .handle(new HttpRequest('GET', this.probeUrl))
      .pipe(
        filter((event) => event.type === HttpEventType.Response),
        timeout(PROBE_TIMEOUT_MS),
      )
      .subscribe({
        next: () => this.finishProbe(true),
        error: (error: { status?: number }) => this.finishProbe((error.status ?? 0) > 0),
      });
  }

  private finishProbe(reachable: boolean): void {
    this.probeInFlight = false;
    if (reachable) {
      this.noteSuccess();
      return;
    }
    if (this.failing()) {
      this.scheduleProbe();
    }
  }
}

export function injectOffline(): Signal<boolean> {
  return inject(ConnectivityService).offline;
}
