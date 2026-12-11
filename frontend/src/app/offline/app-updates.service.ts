import { DestroyRef, Injectable, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router } from '@angular/router';
import { SwUpdate } from '@angular/service-worker';
import {
  Observable,
  catchError,
  exhaustMap,
  filter,
  from,
  fromEvent,
  map,
  merge,
  of,
  switchMap,
  take,
} from 'rxjs';
import { PAGE_RELOAD } from '../core/page-reload';
import { isTabHidden } from '../core/tab-visibility';
import { ConnectivityService } from './connectivity.service';

/** Moves the app onto a new build the service worker has ready, never mid-article. */
@Injectable({ providedIn: 'root' })
export class AppUpdates {
  private readonly swUpdate = inject(SwUpdate);
  private readonly router = inject(Router);
  private readonly reloadPage = inject(PAGE_RELOAD);
  private readonly destroyRef = inject(DestroyRef);
  private readonly connectivity = inject(ConnectivityService);

  start(): void {
    if (!this.swUpdate.isEnabled) return;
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

  private quietMoments(): Observable<unknown> {
    const tabShown = fromEvent(document, 'visibilitychange').pipe(
      filter(() => !isTabHidden() && !this.isArticleOpen(this.router.url)),
    );
    const listReached = this.router.events.pipe(
      filter((event) => event instanceof NavigationEnd),
      filter((event) => !this.isArticleOpen(event.urlAfterRedirects)),
    );
    return merge(tabShown, listReached).pipe(filter(() => !this.connectivity.unreachable()));
  }

  private isArticleOpen(url: string): boolean {
    return this.router.parseUrl(url).queryParamMap.has('entry');
  }

  /** False when activation failed: the update then waits for the next quiet moment. */
  private activateUpdate(): Observable<boolean> {
    return from(this.swUpdate.activateUpdate()).pipe(
      map(() => true),
      catchError(() => of(false)),
    );
  }
}
