import { Injectable, computed, inject } from '@angular/core';
import { UserDeviceStorage } from './user-device-storage';

const NAME = 'sidebarCounts';

/** Whether the sidebar shows its unread counts; chosen per device. */
@Injectable({ providedIn: 'root' })
export class SidebarCountsService {
  private readonly storage = inject(UserDeviceStorage);

  readonly visible = computed(() => this.storage.read(NAME) !== 'off');

  setVisible(visible: boolean): void {
    this.storage.write(NAME, visible ? 'on' : 'off');
  }
}
