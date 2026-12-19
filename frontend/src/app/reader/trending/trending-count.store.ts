import { Injectable, inject } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { TrendingApi } from './trending-api';
import { onTrendingSwitch } from './trending-switch';

/** The sidebar's Trending badge: how many stories the 24h tab shows, opened or not (#3075). Asks nothing while
 *  the reader has Trending switched off. */
@Injectable({ providedIn: 'root' })
export class TrendingCountStore {
  private readonly api = inject(TrendingApi);
  private readonly preferences = inject(PreferencesService);
  private readonly loads = new StaleGatedLoad();

  readonly stories = accountSignal(0);

  constructor() {
    onIdentityChange(() => this.loads.forget());
    onTrendingSwitch(
      () => this.load(),
      () => this.clear(),
    );
  }

  load(): void {
    if (!this.preferences.trendingEnabled()) return;
    this.loads.run(this.api.count(), (count) => this.stories.set(count.stories));
  }

  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }

  private clear(): void {
    this.loads.forget();
    this.stories.set(0);
  }
}
