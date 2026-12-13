import { Injectable, effect, inject, untracked } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { TrendingApi } from './trending-api';
import { TrendingUnopened } from './trending.models';
import { NO_TRENDING_UNOPENED, sameTrendingUnopened } from './trending-window';
import { TrendingWindowService } from './trending-window.service';

/** The sidebar's Trending badge: unopened stories in the window the sidebar links to (#2017, #2913). Asks nothing
 *  while the reader has Trending switched off. */
@Injectable({ providedIn: 'root' })
export class TrendingUnopenedStore {
  private readonly api = inject(TrendingApi);
  private readonly trendingWindow = inject(TrendingWindowService);
  private readonly preferences = inject(PreferencesService);
  private readonly loads = new StaleGatedLoad();
  private readonly answered = accountSignal(false);

  readonly unopened = accountSignal<TrendingUnopened>(NO_TRENDING_UNOPENED, {
    equal: sameTrendingUnopened,
  });

  constructor() {
    onIdentityChange(() => this.loads.forget());
    // The badge counts another window than the sidebar now links to: ask for that one.
    effect(() => {
      if (!this.answered()) return;
      if (this.trendingWindow.window() === this.unopened().window) return;
      untracked(() => this.load());
    });
    let wasEnabled = untracked(this.preferences.trendingEnabled);
    effect(() => {
      const enabled = this.preferences.trendingEnabled();
      if (enabled === wasEnabled) return;
      wasEnabled = enabled;
      untracked(() => (enabled ? this.load() : this.clear()));
    });
  }

  load(): void {
    if (!this.preferences.trendingEnabled()) return;
    this.loads.run(this.api.unopened(this.trendingWindow.window()), (unopened) => {
      this.unopened.set(unopened);
      this.answered.set(true);
    });
  }

  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }

  private clear(): void {
    this.loads.forget();
    this.unopened.set(NO_TRENDING_UNOPENED);
    this.answered.set(false);
  }
}
