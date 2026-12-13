import { Injectable, effect, inject, untracked } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { TrendingApi } from './trending-api';
import { TrendingUnopened } from './trending.models';
import { NO_TRENDING_UNOPENED, sameTrendingUnopened } from './trending-window';
import { TrendingWindowService } from './trending-window.service';

/** The sidebar's Trending badge: unopened stories in the window the sidebar links to (#2017, #2913). */
@Injectable({ providedIn: 'root' })
export class TrendingUnopenedStore {
  private readonly api = inject(TrendingApi);
  private readonly trendingWindow = inject(TrendingWindowService);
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
  }

  load(): void {
    this.loads.run(this.api.unopened(this.trendingWindow.window()), (unopened) => {
      this.unopened.set(unopened);
      this.answered.set(true);
    });
  }

  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }
}
