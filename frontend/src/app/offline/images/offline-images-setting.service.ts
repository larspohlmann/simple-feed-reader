import { Injectable, Signal, computed, inject } from '@angular/core';
import { UserDeviceStorage } from '../../core/preferences/user-device-storage';

const NAME = 'offlineImages';

/** Whether Kept articles' images are downloaded for offline reading; per device, since it is a bandwidth choice. */
@Injectable({ providedIn: 'root' })
export class OfflineImagesSetting {
  private readonly storage = inject(UserDeviceStorage);

  readonly enabled: Signal<boolean> = computed(() => this.storage.read(NAME) === 'on');

  setEnabled(enabled: boolean): void {
    this.storage.write(NAME, enabled ? 'on' : 'off');
  }
}
