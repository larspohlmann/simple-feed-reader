import { Dialog } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, effect, inject, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Params, Router } from '@angular/router';
import { EMPTY, Observable, Subscription, catchError, filter, map, tap, throwError } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { Problem, parseProblem } from '../../core/problem';
import { ToastService } from '../../shared/toast/toast.service';
import { parseHttpUrl } from '../../shared/url-host';
import { OpenUrlDialogComponent, OpenUrlDialogData } from '../open-url/open-url-dialog.component';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { injectReplaceQueryParameters } from '../query/inject-replace-query-parameters';
import { entryIdFromParam } from '../query/slug';
import { linkParam, signedUrlFromParam } from '../query/link-param';
import { RelatedTrail, TrailStop, sameStop } from '../article/related-articles/related-trail';
import { OpenedUrl, OpenedPageApi } from '../opened-page-api';

/** Opens any web address in the reader, from a caller, its own dialog or the route's `?open=`. */
@Injectable()
export class UrlOpener {
  private readonly api = inject(OpenedPageApi);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly toast = inject(ToastService);
  private readonly dialog = inject(Dialog);
  private readonly trail = inject(RelatedTrail);
  private readonly destroyRef = inject(DestroyRef);
  private readonly signedIn = inject(TokenStore).isAuthenticated;

  private readonly queryParameters = injectQueryParameters();
  private readonly replaceAddress = injectReplaceQueryParameters();
  private readonly requestedUrl = computed(() => this.queryParameters().get('open'));
  readonly requesting = computed(() => !!this.requestedUrl());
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

  askForUrl(): void {
    this.dialog.open<void, OpenUrlDialogData>(OpenUrlDialogComponent, {
      panelClass: 'app-dialog',
      data: { open: (url) => this.open(url) },
    });
  }

  dropRequest(): void {
    this.replaceAddress({ open: null });
  }

  /** Errors with a `Problem`; completes without opening anything once the user is signed out. */
  open(url: string): Observable<void> {
    return this.fetchOpenedUrl(url).pipe(
      tap((opened) => this.navigate(paramsOpening(opened))),
      map(() => undefined),
    );
  }

  /** Completes in every case: a refusal is shown as a toast, and nothing opens once another page is on top. */
  openFromArticle(url: string): Observable<void> {
    const asked = this.trail.chain().at(-1);
    return this.fetchOpenedUrl(url).pipe(
      takeUntilDestroyed(this.destroyRef),
      tap((opened) => {
        if (asked !== undefined && this.isOnTop(asked)) this.navigateFromArticle(asked, opened);
      }),
      map(() => undefined),
      catchError((problem: Problem) => {
        if (asked !== undefined && this.isOnTop(asked)) this.toast.showProblem(problem);
        return EMPTY;
      }),
    );
  }

  private isOnTop(stop: TrailStop): boolean {
    const top = this.trail.chain().at(-1);
    return top !== undefined && sameStop(top, stop);
  }

  private navigateFromArticle(asked: TrailStop, opened: OpenedUrl): void {
    const next = resolveNextStop(asked, opened);
    if (sameStop(next, asked)) return;
    this.trail.record();
    this.navigate({ entry: next.entry, link: next.link });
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
    if (!this.hasNewArticle(articlesBefore)) this.toast.showProblem(problem);
    this.replaceAddress({ open: null });
  }

  private hasNewArticle(articlesBefore: readonly string[]): boolean {
    return this.openArticles().some((param) => !articlesBefore.includes(param));
  }

  /** Silent once signed out: a navigation would supersede the one to the login. */
  private fetchOpenedUrl(url: string): Observable<OpenedUrl> {
    return this.api.openUrl(url).pipe(
      filter(() => this.signedIn()),
      catchError((error: HttpErrorResponse) =>
        this.signedIn() ? throwError(() => parseProblem(error)) : EMPTY,
      ),
    );
  }

  private navigate(queryParams: Params): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams,
      queryParamsHandling: 'merge',
    });
  }
}

/** Where `asked` leads once it opens the page; `asked` itself when it already shows it. */
function resolveNextStop(asked: TrailStop, { entryId, link }: OpenedUrl): TrailStop {
  if (entryId !== null) {
    const isBeneath = entryId === entryIdFromParam(asked.entry);
    return { entry: isBeneath ? asked.entry : String(entryId), link: null };
  }
  if (link === null || showsPage(asked, link.url)) return asked;
  return {
    entry: asked.link === null ? asked.entry : null,
    link: linkParam({ url: link.url, token: link.readerToken }),
  };
}

/** A link to another section of the open page names the same page. */
function showsPage(stop: TrailStop, url: string): boolean {
  const shown = signedUrlFromParam(stop.link);
  return shown !== null && stripFragment(shown.url) === stripFragment(url);
}

function stripFragment(url: string): string {
  const parsed = parseHttpUrl(url);
  if (parsed === null) return url;
  parsed.hash = '';
  return parsed.href;
}

function paramsOpening({ entryId, link }: OpenedUrl): Params {
  return {
    entry: entryId === null ? null : String(entryId),
    link: link === null ? null : linkParam({ url: link.url, token: link.readerToken }),
    open: null,
  };
}
