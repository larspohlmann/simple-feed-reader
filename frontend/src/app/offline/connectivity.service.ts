import { HttpBackend, HttpEventType, HttpRequest } from '@angular/common/http';
import { DestroyRef, Injectable, Signal, inject, signal } from '@angular/core';
import { Observable, catchError, filter, firstValueFrom, map, of, timeout } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { DEFAULT_OFFLINE_AFTER, toOfflineAfterMs } from './offline-after';
import { OfflineMode } from './offline-settings.service';

export const OFFLINE_AFTER_MS = toOfflineAfterMs(DEFAULT_OFFLINE_AFTER);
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
  private readonly modeState = signal<OfflineMode>('automatic');
  private offlineAfterMs = OFFLINE_AFTER_MS;
  private offlineTimer: ReturnType<typeof setTimeout> | null = null;
  private probeTimer: ReturnType<typeof setTimeout> | null = null;
  private probeAnswer: ((reachable: boolean) => void) | null = null;

  readonly offline: Signal<boolean> = this.offlineState.asReadonly();
  readonly unreachable: Signal<boolean> = this.failing.asReadonly();
  readonly mode: Signal<OfflineMode> = this.modeState.asReadonly();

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

  applySettings(mode: OfflineMode, offlineAfterMs: number): void {
    this.offlineAfterMs = offlineAfterMs;
    if (mode === this.modeState()) {
      return;
    }
    this.modeState.set(mode);
    switch (mode) {
      case 'on':
        this.forceOffline();
        return;
      case 'off':
        this.leaveOfflineForGood();
        return;
      case 'automatic':
        this.goOnline();
        this.recheck();
    }
  }

  checkNow(): Promise<boolean> {
    return firstValueFrom(this.fetchReachable(), { defaultValue: false });
  }

  goOnline(): void {
    this.clearTimers();
    this.failing.set(false);
    this.offlineState.set(false);
  }

  noteFailure(): void {
    if (this.failing() || this.modeState() === 'on') {
      return;
    }
    this.failing.set(true);
    if (this.modeState() === 'automatic') {
      this.offlineTimer = setTimeout(() => this.offlineState.set(true), this.offlineAfterMs);
    }
    this.scheduleProbe();
  }

  noteSuccess(): void {
    if (this.modeState() === 'on') {
      return;
    }
    this.goOnline();
  }

  goOffline(): void {
    if (this.modeState() !== 'automatic') {
      return;
    }
    this.clearTimers();
    this.failing.set(true);
    this.offlineState.set(true);
    if (this.probeAnswer === null) {
      this.scheduleProbe();
    }
  }

  private forceOffline(): void {
    this.clearTimers();
    this.failing.set(true);
    this.offlineState.set(true);
  }

  private leaveOfflineForGood(): void {
    this.clearOfflineTimer();
    this.offlineState.set(false);
    if (this.failing() && this.probeAnswer === null) {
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
    this.startProbe((reachable) => this.finishProbe(reachable));
  }

  private recheck(): void {
    const settle = (reachable: boolean): void =>
      reachable ? this.noteSuccess() : this.noteFailure();
    if (this.probeAnswer !== null) {
      this.probeAnswer = settle;
      return;
    }
    this.startProbe(settle);
  }

  private startProbe(answer: (reachable: boolean) => void): void {
    if (this.probeAnswer !== null || this.modeState() === 'on') {
      return;
    }
    this.clearProbeTimer();
    this.probeAnswer = answer;
    this.fetchReachable().subscribe((reachable) => {
      const settle = this.probeAnswer;
      this.probeAnswer = null;
      settle?.(reachable);
    });
  }

  private fetchReachable(): Observable<boolean> {
    return this.backend.handle(new HttpRequest('GET', this.probeUrl)).pipe(
      filter((event) => event.type === HttpEventType.Response),
      timeout(PROBE_TIMEOUT_MS),
      map(() => true),
      catchError((error: { status?: number }) => of((error.status ?? 0) > 0)),
    );
  }

  private finishProbe(reachable: boolean): void {
    if (this.modeState() === 'on') {
      return;
    }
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
