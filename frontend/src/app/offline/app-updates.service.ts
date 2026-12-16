import { DestroyRef, Injectable, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router } from '@angular/router';
import { SwUpdate } from '@angular/service-worker';
import {
  Observable,
  Subject,
  catchError,
  exhaustMap,
  filter,
  from,
  map,
  merge,
  of,
  switchMap,
  take,
  throttleTime,
  timeout,
} from 'rxjs';
import { PAGE_RELOAD } from '../core/page-reload';
import { onTabVisibilityChange } from '../core/tab-visibility';
import { namesArticle } from '../reader/query/names-article';
import { ConnectivityService } from './connectivity.service';

export const UPDATE_CHECK_INTERVAL_MS = 5 * 60_000;
export const FRESH_FRONTEND_TIMEOUT_MS = 20_000;

/** Moves the app onto a new build the service worker has ready, never mid-article. */
@Injectable({ providedIn: 'root' })
export class AppUpdates {
  private readonly swUpdate = inject(SwUpdate);
  private readonly router = inject(Router);
  private readonly reloadPage = inject(PAGE_RELOAD);
  private readonly destroyRef = inject(DestroyRef);
  private readonly connectivity = inject(ConnectivityService);

  private readonly tabShown = new Subject<void>();

  constructor() {
    onTabVisibilityChange((hidden) => {
      if (!hidden) this.tabShown.next();
    });
  }

  start(): void {
    if (!this.swUpdate.isEnabled) return;
    this.checkOnResume();
    this.swUpdate.unrecoverable
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe(() => this.reloadPage());
    this.swUpdate.versionUpdates
      .pipe(
        filter((event) => event.type === 'VERSION_READY'),
        take(1),
        switchMap(() => this.quietMoments()),
        exhaustMap(() => this.activateUpdate()),
        filter((activated) => activated),
        take(1),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe(() => this.reloadPage());
  }

  /** A plain reload is answered with the old build, as long as the worker has not fetched the new one. */
  reloadOntoFreshFrontend(): void {
    if (!this.swUpdate.isEnabled) {
      this.reloadPage();
      return;
    }
    from(this.swUpdate.checkForUpdate())
      .pipe(
        timeout(FRESH_FRONTEND_TIMEOUT_MS),
        catchError(() => of(false)),
      )
      .subscribe(() => this.reloadPage());
  }

  /** The worker itself only checks on a page load, which a resumed home-screen app never does. */
  private checkOnResume(): void {
    this.tabShown
      .pipe(
        filter(() => !this.connectivity.unreachable()),
        throttleTime(UPDATE_CHECK_INTERVAL_MS),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe(() => void this.swUpdate.checkForUpdate().catch(() => undefined));
  }

  private quietMoments(): Observable<unknown> {
    const shownWithoutArticle = this.tabShown.pipe(
      filter(() => !this.isArticleOpen(this.router.url)),
    );
    const listReached = this.router.events.pipe(
      filter((event) => event instanceof NavigationEnd),
      filter((event) => !this.isArticleOpen(event.urlAfterRedirects)),
    );
    return merge(shownWithoutArticle, listReached).pipe(
      filter(() => !this.connectivity.unreachable()),
    );
  }

  private isArticleOpen(url: string): boolean {
    return namesArticle(this.router.parseUrl(url).queryParamMap);
  }

  /** False when activation failed: the update then waits for the next quiet moment. */
  private activateUpdate(): Observable<boolean> {
    return from(this.swUpdate.activateUpdate()).pipe(
      map(() => true),
      catchError(() => of(false)),
    );
  }
}
