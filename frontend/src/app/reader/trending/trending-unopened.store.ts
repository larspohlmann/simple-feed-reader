import { Injectable, effect, inject, signal, untracked } from '@angular/core';
import { EMPTY, Subject, catchError, switchMap } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { TrendingApi } from './trending-api';
import { TrendingUnopened, TrendingWindow } from './trending.models';
import { NO_TRENDING_UNOPENED, sameTrendingUnopened } from './trending-window';
import { TrendingWindowService } from './trending-window.service';

/**
 * The sidebar's Trending badge: unopened stories in the window the sidebar links to (#2017). Its own request,
 * so a failing Trending read leaves the sidebar counts standing (#2913); it reloads whenever they do.
 */
@Injectable({ providedIn: 'root' })
export class TrendingUnopenedStore {
  private readonly api = inject(TrendingApi);
  private readonly trendingWindow = inject(TrendingWindowService);
  private readonly subscriptions = inject(SubscriptionsStore);
  /** `null` drops the answer still on the wire, as a sign-out must. */
  private readonly requests = new Subject<TrendingWindow | null>();

  readonly unopened = signal<TrendingUnopened>(NO_TRENDING_UNOPENED, {
    equal: sameTrendingUnopened,
  });

  constructor() {
    this.requests
      .pipe(
        switchMap((window) =>
          window === null ? EMPTY : this.api.unopened(window).pipe(catchError(() => EMPTY)),
        ),
      )
      .subscribe((unopened) => this.unopened.set(unopened));
    onIdentityChange(() => {
      this.requests.next(null);
      this.unopened.set(NO_TRENDING_UNOPENED);
    });
    effect(() => {
      const window = this.trendingWindow.window();
      if (this.subscriptions.countsAsked() === 0) return;
      untracked(() => this.requests.next(window));
    });
  }
}
