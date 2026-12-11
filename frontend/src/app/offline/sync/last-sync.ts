import { Injectable, Signal, computed, inject } from '@angular/core';
import { UserDeviceStorage } from '../../core/preferences/user-device-storage';

const LAST_SYNC_NAME = 'offlineLastSync';

@Injectable({ providedIn: 'root' })
export class LastSync {
  private readonly storage = inject(UserDeviceStorage);

  readonly at: Signal<number | null> = computed(() => parseTime(this.storage.read(LAST_SYNC_NAME)));

  record(time: number): void {
    this.storage.write(LAST_SYNC_NAME, String(time));
  }
}

function parseTime(stored: string | null): number | null {
  const time = Number(stored);
  return stored === null || !Number.isFinite(time) ? null : time;
}
