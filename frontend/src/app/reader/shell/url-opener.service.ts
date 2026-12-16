import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, effect, inject, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import {
  ActivatedRoute,
  NavigationBehaviorOptions,
  Params,
  Router,
  convertToParamMap,
} from '@angular/router';
import { Observable, Subscription, catchError, map, throwError } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { Problem, parseProblem } from '../../core/problem';
import { ToastService } from '../../shared/toast/toast.service';
import { linkParam } from '../query/link-param';
import { OpenedUrl, ReaderApi } from '../reader-api';

/** Opens any web address in the reader, from a caller or from the route's `?open=`. */
@Injectable()
export class UrlOpener {
  private readonly api = inject(ReaderApi);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly toast = inject(ToastService);
  private readonly signedIn = inject(TokenStore).isAuthenticated;

  private readonly queryParameters = toSignal(this.route.queryParamMap, {
    initialValue: convertToParamMap({}),
  });
  private readonly requestedUrl = computed(() => this.queryParameters().get('open'));
  private readonly openArticles = computed(() =>
    [this.queryParameters().get('entry'), this.queryParameters().get('link')].filter(
      (param) => param !== null,
    ),
  );

  constructor() {
    effect((onCleanup) => {
      const url = this.requestedUrl();
      if (url === null) return;
      const opening = untracked(() => this.openRequested(url));
      onCleanup(() => opening.unsubscribe());
    });
  }

  /** Errors with a `Problem`. */
  open(url: string): Observable<void> {
    return this.fetchOpenedUrl(url).pipe(map((opened) => this.navigate(paramsOpening(opened))));
  }

  private openRequested(url: string): Subscription {
    if (url === '') {
      this.replaceAddress({ open: null });
      return Subscription.EMPTY;
    }
    const articlesBefore = this.openArticles();
    return this.fetchOpenedUrl(url).subscribe({
      next: (opened) =>
        this.replaceAddress(
          this.hasNewArticle(articlesBefore) ? { open: null } : paramsOpening(opened),
        ),
      error: (problem: Problem) => this.refuseRequested(problem, articlesBefore),
    });
  }

  private refuseRequested(problem: Problem, articlesBefore: readonly string[]): void {
    // The interceptor is on its way to the login, which returns to this address.
    if (!this.signedIn()) return;
    if (!this.hasNewArticle(articlesBefore)) this.toast.showProblem(problem);
    this.replaceAddress({ open: null });
  }

  private hasNewArticle(articlesBefore: readonly string[]): boolean {
    return this.openArticles().some((param) => !articlesBefore.includes(param));
  }

  private fetchOpenedUrl(url: string): Observable<OpenedUrl> {
    return this.api
      .openUrl(url)
      .pipe(catchError((error: HttpErrorResponse) => throwError(() => parseProblem(error))));
  }

  private replaceAddress(queryParams: Params): void {
    this.navigate(queryParams, { replaceUrl: true });
  }

  private navigate(queryParams: Params, history: NavigationBehaviorOptions = {}): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams,
      queryParamsHandling: 'merge',
      ...history,
    });
  }
}

function paramsOpening({ entryId, link }: OpenedUrl): Params {
  return {
    entry: entryId === null ? null : String(entryId),
    link: link === null ? null : linkParam({ url: link.url, token: link.readerToken }),
    open: null,
  };
}
