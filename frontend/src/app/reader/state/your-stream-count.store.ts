import { Injectable, inject } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { ReaderApi } from '../reader-api';
import { NO_YOUR_STREAM_TALLY, sameYourStreamTally } from '../sidebar-totals';
import { StaleGatedLoad } from './stale-gated-load';

/** Your stream's sidebar row: whether it shows, and its counts. */
@Injectable({ providedIn: 'root' })
export class YourStreamCountStore {
  private readonly api = inject(ReaderApi);
  private readonly loads = new StaleGatedLoad();
  private readonly storedTally = accountSignal(NO_YOUR_STREAM_TALLY, {
    equal: sameYourStreamTally,
  });
  readonly tally = this.storedTally.asReadonly();

  constructor() {
    onIdentityChange(() => this.loads.forget());
  }

  load(): void {
    this.loads.run(this.api.yourStreamCount(), (tally) => this.storedTally.set(tally));
  }

  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }

  /** Drops the answer on the wire too: it was counted before the list was read. */
  markListRead(): void {
    this.loads.supersede();
    this.storedTally.update((tally) => ({ ...tally, unreadCount: 0 }));
  }
}
