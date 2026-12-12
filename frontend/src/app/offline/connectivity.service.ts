import { HttpBackend, HttpEventType, HttpHeaders, HttpRequest } from '@angular/common/http';
import { DestroyRef, Injectable, Signal, computed, inject, signal } from '@angular/core';
import { Observable, catchError, filter, firstValueFrom, map, of, timeout } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { DEFAULT_OFFLINE_AFTER, toOfflineAfterMs } from './offline-after';
import { OfflineMode } from './offline-settings.service';

export const OFFLINE_AFTER_MS = toOfflineAfterMs(DEFAULT_OFFLINE_AFTER);
export const PROBE_EVERY_MS = 5_000;
export const PROBE_WHILE_OFFLINE_MS = 10_000;
export const PROBE_TIMEOUT_MS = 5_000;
export const STALL_AFTER_MS = 10_000;

/** Angular's service worker turns a failed fetch into a synthetic 504, so a dead connection would read as an answer. */
export const PAST_SERVICE_WORKER = { 'ngsw-bypass': 'true' };

type Link = 'up' | 'failing' | 'down';

@Injectable({ providedIn: 'root' })
export class ConnectivityService {
  private readonly backend = inject(HttpBackend);
  private readonly probeUrl = `${inject(API_BASE_URL)}/api/health`;
  private readonly link = signal<Link>('up');
  private readonly modeState = signal<OfflineMode>('off');
  private offlineAfterMs = OFFLINE_AFTER_MS;
  private offlineTimer: ReturnType<typeof setTimeout> | null = null;
  private probeTimer: ReturnType<typeof setTimeout> | null = null;
  private probeInFlight = false;
  private successes = 0;

  readonly mode: Signal<OfflineMode> = this.modeState.asReadonly();
  readonly offline: Signal<boolean> = computed(
    () => this.mode() === 'on' || (this.mode() === 'automatic' && this.link() === 'down'),
  );
  readonly unreachable: Signal<boolean> = computed(
    () => this.mode() === 'on' || this.link() !== 'up',
  );

  constructor() {
    const onOffline = (): void => this.noteFailure();
    const onOnline = (): void => {
      if (this.link() !== 'up') {
        this.probeNow();
      }
    };
    window.addEventListener('offline', onOffline);
    window.addEventListener('online', onOnline);
    inject(DestroyRef).onDestroy(() => {
      window.removeEventListener('offline', onOffline);
      window.removeEventListener('online', onOnline);
      this.clearOfflineTimer();
      this.clearProbeTimer();
    });
  }

  applySettings(mode: OfflineMode, offlineAfterMs: number): void {
    this.offlineAfterMs = offlineAfterMs;
    if (mode === this.modeState()) {
      return;
    }
    this.modeState.set(mode);
    if (mode === 'on') {
      this.clearProbeTimer();
      return;
    }
    if (mode === 'automatic') {
      this.moveTo('up');
    }
    this.probeNow();
  }

  checkNow(): Promise<boolean> {
    return firstValueFrom(this.fetchReachable(), { defaultValue: false });
  }

  async confirmReachable(): Promise<boolean> {
    if (!this.unreachable()) return true;
    if (!this.mayProbe()) return false;
    const reachable = await this.checkNow();
    if (reachable) this.noteSuccess();
    return reachable;
  }

  goOnline(): void {
    this.noteSuccess();
  }

  noteSuccess(): void {
    this.successes++;
    this.moveTo('up');
  }

  noteFailure(): void {
    if (this.link() === 'up') {
      this.moveTo('failing');
    }
    this.ensureProbe();
  }

  goOffline(): void {
    this.moveTo('down');
    this.ensureProbe();
  }

  private moveTo(link: Link): void {
    this.clearOfflineTimer();
    if (link === 'up') {
      this.clearProbeTimer();
    }
    if (link === 'failing') {
      this.offlineTimer = setTimeout(() => this.moveTo('down'), this.offlineAfterMs);
    }
    this.link.set(link);
  }

  private mayProbe(): boolean {
    return this.modeState() !== 'on';
  }

  private ensureProbe(): void {
    if (this.probeInFlight || this.probeTimer !== null || !this.mayProbe()) {
      return;
    }
    const delay = this.offline() ? PROBE_WHILE_OFFLINE_MS : PROBE_EVERY_MS;
    this.probeTimer = setTimeout(() => this.probeNow(), delay);
  }

  private probeNow(): void {
    if (this.probeInFlight || !this.mayProbe()) {
      return;
    }
    this.clearProbeTimer();
    this.probeInFlight = true;
    const successesAtSend = this.successes;
    this.fetchReachable().subscribe((reachable) => {
      this.probeInFlight = false;
      this.answer(reachable, successesAtSend);
    });
  }

  private answer(reachable: boolean, successesAtSend: number): void {
    if (reachable) {
      this.noteSuccess();
    } else if (this.successes === successesAtSend) {
      this.noteFailure();
    } else if (this.link() !== 'up') {
      this.ensureProbe();
    }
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

  private fetchReachable(): Observable<boolean> {
    const probe = new HttpRequest('GET', this.probeUrl, {
      headers: new HttpHeaders(PAST_SERVICE_WORKER),
    });
    return this.backend.handle(probe).pipe(
      filter((event) => event.type === HttpEventType.Response),
      timeout(PROBE_TIMEOUT_MS),
      map(() => true),
      catchError((error: { status?: number }) => of((error.status ?? 0) > 0)),
    );
  }
}

export function injectOffline(): Signal<boolean> {
  return inject(ConnectivityService).offline;
}
