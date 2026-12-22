import { Injectable, inject } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { ReaderApi } from '../reader-api';
import { StaleGatedLoad } from './stale-gated-load';

/** The For you badge: how many picks are unread. */
@Injectable({ providedIn: 'root' })
export class ForYouCountStore {
  private readonly api = inject(ReaderApi);
  private readonly loads = new StaleGatedLoad();
  private readonly storedUnread = accountSignal(0);
  readonly unread = this.storedUnread.asReadonly();

  constructor() {
    onIdentityChange(() => this.loads.forget());
  }

  load(): void {
    this.loads.run(this.api.forYouCount(), (count) => this.storedUnread.set(count.unreadCount));
  }

  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }

  /** Drops the answer on the wire too: it was counted before the list was read. */
  markListRead(): void {
    this.loads.supersede();
    this.storedUnread.set(0);
  }
}
