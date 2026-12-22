import { Injectable, computed, inject } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import {
  NO_NOTIFICATION_COUNTS,
  notificationCountsFrom,
  sameNotificationCounts,
  totalUnseen,
  unseenNetworks,
} from '../state/notification-counts';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { NotificationsApi } from './notifications-api';

/** The unseen social notifications per network; only the server moves them (#2240). */
@Injectable({ providedIn: 'root' })
export class NotificationCountStore {
  private readonly api = inject(NotificationsApi);
  private readonly loads = new StaleGatedLoad();
  private readonly storedCounts = accountSignal(NO_NOTIFICATION_COUNTS, {
    equal: sameNotificationCounts,
  });
  readonly counts = this.storedCounts.asReadonly();
  readonly unseenNetworks = computed(() => unseenNetworks(this.counts()));
  readonly unseenTotal = computed(() => totalUnseen(this.counts()));

  constructor() {
    onIdentityChange(() => this.loads.forget());
  }

  load(): void {
    this.loads.run(this.api.counts(), (response) =>
      this.storedCounts.set(notificationCountsFrom(response.networks)),
    );
  }

  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }
}
