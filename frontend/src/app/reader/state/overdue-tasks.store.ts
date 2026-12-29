import { Injectable, inject } from '@angular/core';
import { OverdueTasksApi } from '../overdue-tasks-api';
import { AuthService } from '../../core/auth/auth.service';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { StaleGatedLoad } from './stale-gated-load';

/** The background tasks without a good run for over an hour; only an admin may ask (#3342). */
@Injectable({ providedIn: 'root' })
export class OverdueTasksStore {
  private readonly api = inject(OverdueTasksApi);
  private readonly auth = inject(AuthService);
  private readonly loads = new StaleGatedLoad();
  private readonly storedCount = accountSignal(0);
  readonly count = this.storedCount.asReadonly();

  constructor() {
    onIdentityChange(() => this.loads.forget());
  }

  reloadIfStale(): void {
    if (!this.auth.isAdmin() || !this.loads.isStale()) return;
    this.loads.run(this.api.overdueTasks(), (response) => this.storedCount.set(response.overdue));
  }
}
