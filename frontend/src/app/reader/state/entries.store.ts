import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, Signal, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import {
  Observable,
  Subject,
  Subscription,
  catchError,
  finalize,
  from,
  map,
  of,
  scan,
  switchMap,
  throwError,
} from 'rxjs';
import { wireTimestamp } from '../../core/wire-timestamp';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { ReaderApi } from '../reader-api';
import { EntryDetailDto, EntryDto, EntryQuery, EntryStatePatch } from '../models';
import { ExclusionSurface, SURFACE_DESCRIPTOR } from '../feed-exclusions';
import { ListItem, entriesOf, leadOf } from './list-item';
import { RetryableFailure } from './retryable-failure';
import { LandedList } from './landed-list';
import { MatchedWords } from './matched-words';
import { DetailStateAdopter, EntryRowCache, StateActOutcome } from './entry-row-cache';
import { HeldItem } from './held-item';
import { EntryStatesLoader } from './entry-states-loader';
import { parseProblem } from '../../core/problem';
import { ListDebug } from './list-debug';
import { ListPage } from './list-page';
import { pickEntryState } from './entry-state';
import { OfflineReading } from '../../offline/reading/offline-reading.service';
import { injectOffline } from '../../offline/connectivity.service';

/** A first page, and whether it came from the offline library, whose rows carry their own state. */
interface FirstPage {
  readonly page: ListPage;
  readonly stored: boolean;
}

/** `StateActOutcome` for a caller the list's banner already tells what failed. */
export type StateSaveOutcome = Partial<StateActOutcome>;

/** One list (#2329): what it lists, its order, its paging and its banner. Its rows live in `EntryRowCache`, so a
 *  change to one shows in every list that holds it. */
@Injectable({ providedIn: 'root' })
export class EntriesStore {
  private readonly api = inject(ReaderApi);
  private readonly rows = inject(EntryRowCache);
  private readonly states = inject(EntryStatesLoader);
  private readonly offline = injectOffline();
  private readonly offlineReading = inject(OfflineReading);

  private readonly heldItems = signal<HeldItem[]>([]);
  /** The open articles the loaded list does not hold, e.g. a deep link or a related chain; `entries()` never shows them. */
  private readonly unlisted = signal<readonly HeldItem<EntryDto>[]>([]);
  private readonly failure = new RetryableFailure();
  readonly items = computed(() => this.heldItems().map((held) => held.item()));
  /** Every entry the list shows, a story's articles and posts included; for lookups, not for counting rows. */
  readonly entries: Signal<EntryDto[]> = computed(() => this.items().flatMap(entriesOf));
  readonly nextCursor = accountSignal<string | null>(null);
  readonly loading = accountSignal(false);
  /** A mutation that changes the list in place, with no reload to follow — kept off `loading`,
   *  whose true -> false edge the list reads as a finished reload. */
  readonly mutating = accountSignal(false);
  readonly loadingMore = accountSignal(false);
  readonly error = this.failure.problem;
  readonly loadedAt = accountSignal<string>('');
  private readonly batches = accountSignal<readonly ReadonlySet<number>[]>([]);
  /** The lead ids of each batch of new posts, the latest first (#3300). */
  readonly arrivedBatches = this.batches.asReadonly();
  /** Where the first page came from and how long it took; a later page never replaces it. */
  readonly listDebug = accountSignal<ListDebug | null>(null);
  private readonly searchMatches = new MatchedWords();
  readonly matchedWords = this.searchMatches.words;
  private readonly landedLists = new Subject<LandedList>();
  readonly listLanded: Observable<LandedList> = this.landedLists.asObservable();
  /** How many first pages have landed or failed to; unlike `loading`, it also moves when one lands without a load. */
  readonly landings = toSignal(this.listLanded.pipe(scan((count) => count + 1, 0)), {
    initialValue: 0,
  });

  private readonly query = accountSignal<EntryQuery | null>(null);
  /** The list request on the wire, cancelled once a newer load or another account supersedes it: a stale
   *  response can't clobber a fresher one (#158), nor a pending gateway retry fire for a list the user left. */
  private listRequest: Subscription | null = null;

  constructor() {
    onIdentityChange(() => {
      this.listRequest?.unsubscribe();
      this.keep([], []);
    });
    inject(DestroyRef).onDestroy(() => this.rows.release(this));
  }

  load(query: EntryQuery | null): void {
    if (query === null) {
      this.dropList();
      return;
    }
    this.query.set(query);
    // The outgoing list stays rendered until the response lands (#254) — a
    // blank pane made every view switch feel like the full round trip. Only
    // the cursor is dropped, so no pagination can extend the stale list.
    this.nextCursor.set(null);
    this.loading.set(true);
    this.abandonRequests();
    this.loadedAt.set(wireTimestamp(new Date()));
    this.listRequest = this.firstPage(query).subscribe({
      next: (firstPage) => this.land(query, firstPage),
      error: (error: HttpErrorResponse) => {
        // Drop the retained rows: loading ends here, so they would un-dim and
        // turn interactive again while belonging to a view the user has left.
        // A lost connection keeps them, so going offline never empties the list on screen.
        if (error.status !== 0) this.keep([], this.unlisted());
        this.listDebug.set(null);
        this.searchMatches.clear();
        this.failure.report(error, () => this.load(query));
        this.loading.set(false);
        this.landedLists.next({ query, page: null });
      },
    });
  }

  private land(
    query: EntryQuery,
    { page, stored }: FirstPage,
    batches: readonly ReadonlySet<number>[] = [],
  ): void {
    const held = this.rows.cached(page.items);
    this.batches.set(batches);
    this.keep(held, this.unlisted());
    const ids = held.flatMap((item) => item.ids);
    if (stored) this.adoptStoredStates(page, ids);
    else this.states.refresh(ids);
    this.nextCursor.set(page.nextCursor);
    this.listDebug.set(page.debug ?? null);
    this.searchMatches.replaceWith(page);
    this.loading.set(false);
    this.landedLists.next({ query, page });
  }

  private firstPage(query: EntryQuery): Observable<FirstPage> {
    const requested = this.api.entries(query).pipe(map((page) => ({ page, stored: false })));
    if (query.view !== 'kept') return requested;
    if (this.offline()) return this.storedKeptPage(query, requested);
    return requested.pipe(
      catchError((error: HttpErrorResponse) => {
        const failure = throwError(() => error);
        return error.status === 0 ? this.storedKeptPage(query, failure) : failure;
      }),
    );
  }

  private storedKeptPage(
    query: EntryQuery,
    otherwise: Observable<FirstPage>,
  ): Observable<FirstPage> {
    return from(this.offlineReading.buildKeptPage(query)).pipe(
      switchMap((page) => (page ? of({ page, stored: true }) : otherwise)),
    );
  }

  private adoptStoredStates(page: ListPage, ids: number[]): void {
    const states = page.items.flatMap(entriesOf).map(pickEntryState);
    this.rows.adoptStates(states, ids, this.rows.changesSince(ids));
  }

  private dropList(): void {
    this.abandonRequests();
    this.query.set(null);
    this.nextCursor.set(null);
    this.listDebug.set(null);
    this.loading.set(false);
  }

  /** Drops the list request or the later page on the wire, and the failure of the last one. */
  private abandonRequests(): void {
    this.listRequest?.unsubscribe();
    this.loadingMore.set(false);
    this.failure.clear();
  }

  /** Loads the list last asked for again, for a caller that changed it without knowing the view. */
  reload(): void {
    const query = this.query();
    if (query !== null) this.load(query);
  }

  /** Loads the list again only while it shows the surface a switch just changed. */
  reloadIfShowing(surface: ExclusionSurface): void {
    const view = SURFACE_DESCRIPTOR[surface].listView;
    if (view !== null && this.query()?.view === view) this.reload();
  }

  /** Runs `mutation$` with the loading cue raised from the call, not from its
   *  response — so a bulk mark-read shows the wait at once. `reload` refreshes
   *  the list on success (which lowers the cue); a failed mutation lowers it. */
  runThenReload(mutation$: Observable<unknown>, reload: () => void): void {
    this.loading.set(true);
    mutation$.subscribe({ next: () => reload(), error: () => this.loading.set(false) });
  }

  withMutatingCue<T>(mutation$: Observable<T>): Observable<T> {
    this.mutating.set(true);
    return mutation$.pipe(finalize(() => this.mutating.set(false)));
  }

  /** Puts `items`, read at `readAt`, above the list as it stands. A row below that shows one of their entries goes. */
  prepend(items: readonly ListItem[], readAt: string): void {
    const arrived = this.cachedWithState(items);
    const arrivedIds = new Set(arrived.flatMap((item) => item.ids));
    const others = this.heldItems().filter((item) => !item.ids.some((id) => arrivedIds.has(id)));
    this.batches.update((batches) => [collectLeadIds(items), ...batches]);
    this.keep([...arrived, ...others], this.unlisted());
    this.loadedAt.set(readAt);
  }

  /** Shows `page`, the list's first page read elsewhere at `readAt`, as a load would, without asking for it again.
   *  Its `arrived` rows go on top of the others (#3334). */
  replaceWith(page: ListPage, readAt: string, arrived: readonly ListItem[] = []): void {
    const query = this.query();
    if (query === null) return;
    this.abandonRequests();
    this.loadedAt.set(readAt);
    const arrivedIds = collectLeadIds(arrived);
    const items = [...arrived, ...itemsWithout(page.items, arrivedIds)];
    const batches = arrived.length > 0 ? [arrivedIds] : [];
    this.land(query, { page: { ...page, items }, stored: false }, batches);
  }

  loadMore(): void {
    const cursor = this.nextCursor();
    const query = this.query();
    if (!cursor || !query || this.loading() || this.loadingMore()) return;
    this.loadingMore.set(true);
    this.failure.abandonRetry();
    this.listRequest = this.api.entries(query, cursor).subscribe({
      next: (page) => {
        this.keep(
          [...this.heldItems(), ...this.cachedWithState(this.unheld(page.items))],
          this.unlisted(),
        );
        this.nextCursor.set(page.nextCursor);
        this.searchMatches.addFrom(page);
        this.loadingMore.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.report(error, () => this.loadMore());
        this.loadingMore.set(false);
      },
    });
  }

  /** `items` less the ones a row holds already: a post put above the list can sort below its last row. */
  private unheld(items: readonly ListItem[]): ListItem[] {
    const heldIds = new Set(this.heldItems().flatMap((item) => item.ids));
    return itemsWithout(items, heldIds);
  }

  /** The entry with `id`: its listed row, else the unlisted one held for it. */
  entry(id: number): EntryDto | null {
    const listed = this.entries().find((entry) => entry.id === id);
    if (listed) return listed;
    return (
      this.unlisted()
        .find((held) => held.item().id === id)
        ?.item() ?? null
    );
  }

  holdUnlisted(entry: EntryDto, adoptState: DetailStateAdopter): void {
    const held = this.rows.cachedDetail(listRowOf(entry), adoptState);
    const others = this.unlisted().filter((other) => other.item().id !== entry.id);
    this.keep(this.heldItems(), [...others, held]);
    this.states.load(held.ids);
  }

  releaseUnlisted(): void {
    this.keep(this.heldItems(), []);
  }

  releaseUnlistedExcept(ids: ReadonlySet<number>): void {
    const kept = this.unlisted().filter((held) => ids.has(held.item().id));
    if (kept.length === this.unlisted().length) return;
    this.keep(this.heldItems(), kept);
  }

  /** Optimistic patch of one entry's flags in every list that holds it; reverts only that entry if the PATCH
   *  fails (never clobbering pages appended in the meantime), surfaces the error, and reports to `outcome`. */
  setState(entryId: number, patch: EntryStatePatch, outcome: StateSaveOutcome = {}): void {
    this.failure.clear();
    this.rows.saveState(entryId, patch, {
      ...outcome,
      onFailed: (problem) => {
        this.failure.reportProblem(problem, () => this.setState(entryId, patch, outcome));
        outcome.onFailed?.(problem);
      },
    });
  }

  /** `setState` for a mark nobody asked to see fail: it reverts, but shows no error and offers no retry. */
  setStateQuietly(entryId: number, patch: EntryStatePatch, outcome: StateSaveOutcome = {}): void {
    this.rows.saveState(entryId, patch, {
      ...outcome,
      onFailed: (problem) => outcome.onFailed?.(problem),
    });
  }

  /** Clears the banner and runs `request$`; a failure shows the banner with `retry` behind it. */
  runReported<T>(request$: Observable<T>, retry: () => void, outcome: StateSaveOutcome = {}): void {
    this.failure.clear();
    outcome.onStarted?.();
    request$.subscribe({
      next: () => outcome.onSaved?.(),
      error: (error: HttpErrorResponse) => {
        const problem = parseProblem(error);
        this.failure.reportProblem(problem, retry);
        outcome.onFailed?.(problem);
      },
    });
  }

  /** Surfaces a mutation a caller ran outside the store on the same error
   *  banner `load`/`setState` use — for a batch with no single row to revert.
   *  `retry` resubmits exactly that mutation. */
  reportMutationFailure(error: HttpErrorResponse, retry: () => void): void {
    this.failure.report(error, retry);
  }

  /** Replays the request that set the current error. */
  retry(): void {
    this.failure.retry();
  }

  /** Clears the error banner and abandons its pending retry. */
  dismissError(): void {
    this.failure.clear();
  }

  private cachedWithState(items: readonly ListItem[]): HeldItem[] {
    const held = this.rows.cached(items);
    this.states.load(held.flatMap((item) => item.ids));
    return held;
  }

  private keep(items: HeldItem[], unlisted: readonly HeldItem<EntryDto>[]): void {
    this.heldItems.set(items);
    this.unlisted.set(unlisted);
    this.rows.hold(this, new Set([...items, ...unlisted].flatMap((item) => item.ids)));
  }
}

function itemsWithout(items: readonly ListItem[], leadIds: ReadonlySet<number>): ListItem[] {
  return items.filter((item) => !leadIds.has(leadOf(item).id));
}

function collectLeadIds(items: readonly ListItem[]): ReadonlySet<number> {
  return new Set(items.map((item) => leadOf(item).id));
}

/** The list row a detail copy holds: an entry's record is shared, so it never carries the body. */
function listRowOf(entry: EntryDto): EntryDto {
  if (!('contentHtml' in entry)) return entry;
  const row: Partial<EntryDetailDto> = { ...(entry as EntryDetailDto) };
  delete row.contentHtml;
  delete row.chapters;
  delete row.transcript;
  return row as EntryDto;
}
