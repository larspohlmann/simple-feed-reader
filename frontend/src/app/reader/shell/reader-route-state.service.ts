import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, effect, inject, untracked } from '@angular/core';
import { ActivatedRoute, Params, Router, convertToParamMap } from '@angular/router';
import { toSignal } from '@angular/core/rxjs-interop';
import { Observable, Subject, map, tap } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { Problem, parseProblem } from '../../core/problem';
import { ReaderApi } from '../reader-api';
import { EntryBodyService } from '../article/content/entry-body.service';
import { EntriesStore } from '../state/entries.store';
import { EntryDetailResponse } from '../state/completed-entry';
import { DetailStateAdopter, EntryRowCache } from '../state/entry-row-cache';
import { ListPreferences } from '../list/list-preferences.service';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { selectionFromRoute } from '../query/reader-matcher';
import { RelatedTrail, collectEntryIds } from '../article/related-articles/related-trail';
import { sameSelection, trendingWindowOf } from '../query/query';
import { AccountViewContext } from '../query/account-view-context';
import { SignedUrl } from '../query/link-param';
import { namesArticleToReturnTo } from '../query/search-navigation.service';
import { EntryDto } from '../models';
import { LinkCardDto } from '../link-card/link-card';
import { linkCardWithUrl } from '../link-card/link-card-with-url';
import { LinkReaderNavigation } from './link-reader-navigation.service';
import { TrendingWindowService } from '../trending/trending-window.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { ListCover } from './list-cover';
import { OfflineReading } from '../../offline/reading/offline-reading.service';

/** An article neither the server nor the offline library could give. */
export interface UnavailableEntry {
  readonly id: number;
  readonly problem: Problem;
}

@Injectable()
export class ReaderRouteState {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly api = inject(ReaderApi);
  private readonly signedIn = inject(TokenStore).isAuthenticated;
  private readonly bodyService = inject(EntryBodyService);
  private readonly rows = inject(EntryRowCache);
  private readonly routeEntries = inject(EntriesStore);
  private readonly cover = inject(ListCover);
  /** The rows of the list on screen, which an article opens from (#2329). */
  private readonly entries = computed(
    () => this.cover.list()?.context.entries ?? this.routeEntries,
  );
  private readonly listPreferences = inject(ListPreferences);
  private readonly linkNavigation = inject(LinkReaderNavigation);
  private readonly viewContext = inject(AccountViewContext);
  private readonly trendingWindow = inject(TrendingWindowService);
  private readonly preferences = inject(PreferencesService);
  private readonly offlineReading = inject(OfflineReading);
  private readonly trail = inject(RelatedTrail);

  private readonly queryParameters = injectQueryParameters();
  private readonly pathParameters = toSignal(this.route.paramMap, {
    initialValue: convertToParamMap({}),
  });
  private readonly parsed = computed(() =>
    selectionFromRoute(this.pathParameters(), this.queryParameters(), this.viewContext.context()),
  );

  /** Structural equality: an entry-only URL change keeps the reference, so the list does not reload. */
  readonly selection = computed(() => this.listPreferences.appliedTo(this.parsed().selection), {
    equal: sameSelection,
  });
  private readonly inSearch = computed(() => this.parsed().selection.kind === 'search');
  readonly searchedFromArticle = computed(
    () => this.inSearch() && namesArticleToReturnTo(this.queryParameters()),
  );
  readonly entryId = computed(() => this.parsed().entryId);
  /** The open article and every article of the related chain beneath it. */
  private readonly keptEntryIds = computed(() => {
    const ids = collectEntryIds(this.trail.chain());
    const open = this.entryId();
    return new Set(open === null ? ids : [...ids, open]);
  });
  private readonly unavailableEntries = new Subject<UnavailableEntry>();
  readonly entryUnavailable$: Observable<UnavailableEntry> = this.unavailableEntries.asObservable();
  readonly storyId = computed(() => this.parsed().storyId);

  readonly openEntry = computed(() => {
    const id = this.entryId();
    return id == null ? null : this.entries().entry(id);
  });
  /** Identity only: effects keyed on it fire once per opened entry, never on its flag changes. */
  readonly openEntryId = computed(() => this.openEntry()?.id ?? null);
  private readonly openEntryMissing = computed(
    () => this.entryId() !== null && this.openEntry() === null,
  );

  constructor() {
    inject(DestroyRef).onDestroy(() => this.routeEntries.releaseUnlisted());
    effect(() => {
      if (this.inSearch()) return;
      untracked(() => this.listPreferences.endSearch());
    });
    effect(() => {
      const id = this.entryId();
      const entries = this.entries();
      if (id === null || !this.openEntryMissing()) return;
      untracked(() => this.fetchUnlistedEntry(id, entries));
    });
    effect(() => {
      const entries = this.entries();
      const kept = this.keptEntryIds();
      untracked(() => entries.releaseUnlistedExcept(kept));
    });
    // Waits for the account, whose stored window a bare Trending link opens; only the
    // account's own switch, never a stale device cache, may take Trending out of the URL.
    effect(() => {
      const correction = this.parsed().urlCorrection;
      if (correction === null || !this.listPreferences.ready()) return;
      if (correction['view'] === null && !this.preferences.trendingConfirmed()) return;
      untracked(() => this.correctUrl(correction));
    });
    // A bare link opened the stored window, so only a window the URL names changes what is stored.
    effect(() => {
      const window = trendingWindowOf(this.selection());
      if (window === null) return;
      untracked(() => this.trendingWindow.set(window));
    });
  }

  /** The card opened by click, else the one on the entry beneath the link, else the first listed one. */
  findLinkCard(target: SignedUrl, entry: EntryDto | null): LinkCardDto | null {
    return (
      this.linkNavigation.openedCard(target.url) ??
      (entry && linkCardWithUrl([entry], target.url)) ??
      linkCardWithUrl(this.entries().entries(), target.url)
    );
  }

  /** Loads an article into the list on screen, so a route change to it shows it at once. Answers its id. */
  holdEntry(id: number): Observable<number> {
    const entries = this.entries();
    const adoptState = this.rows.detailStateAdopter(id);
    return this.api.entry(id).pipe(
      tap((response) => this.holdResponse(response, entries, adoptState)),
      map(() => id),
    );
  }

  /** So the URL says what the parse opened. */
  private correctUrl(correction: Params): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: correction,
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }

  private fetchUnlistedEntry(id: number, entries: EntriesStore): void {
    if (!this.signedIn()) return;
    const adoptState = this.rows.detailStateAdopter(id);
    this.api.entry(id).subscribe({
      next: (response) => {
        if (!this.keptEntryIds().has(id)) return;
        this.holdResponse(response, entries, adoptState);
      },
      error: (error: HttpErrorResponse) =>
        void this.holdStoredEntry(id, entries, adoptState).then((held) => {
          if (!held && this.signedIn())
            this.unavailableEntries.next({ id, problem: parseProblem(error) });
        }),
    });
  }

  private holdResponse(
    { entry, aiSummary }: EntryDetailResponse,
    entries: EntriesStore,
    adoptState: DetailStateAdopter,
  ): void {
    entries.holdUnlisted(entry, adoptState);
    this.bodyService.seed(entry.id, entry, aiSummary);
  }

  /** Whether the offline library holds the entry. */
  private async holdStoredEntry(
    id: number,
    entries: EntriesStore,
    adoptState: DetailStateAdopter,
  ): Promise<boolean> {
    const [entry, body] = await Promise.all([
      this.offlineReading.findEntry(id),
      this.offlineReading.findBody(id),
    ]);
    if (entry === null) return false;
    if (!this.keptEntryIds().has(id)) return true;
    entries.holdUnlisted(entry, adoptState);
    if (body !== null) this.bodyService.seed(id, body.detail, body.aiSummary);
    return true;
  }
}
