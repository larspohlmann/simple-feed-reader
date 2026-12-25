import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef } from '@angular/core';
import { Observable } from 'rxjs';
import { accountSignal, onIdentityChange } from '../core/auth/session-identity';
import { Problem, parseProblem } from '../core/problem';
import { StaleGatedLoad } from '../reader/state/stale-gated-load';

export const WATCH_POLL_MS = 5000;

/** What a store supplies to have its rows loaded while a page shows them. */
interface WatchedRows<Row> {
  list(): Observable<Row[]>;
  isUnfinished(row: Row): boolean;
  adopted?(before: readonly Row[], fresh: readonly Row[]): void;
}

/** A store's rows, kept between visits: loaded when a page opens and polled while one of them is unfinished. */
export class WatchedList<Row> {
  readonly rows = accountSignal<Row[]>([]);
  readonly loads = new StaleGatedLoad();
  private readonly loadedOnce = accountSignal(false);
  private readonly problem = accountSignal<Problem | null>(null);

  /** Whether a load has succeeded; a later one that fails keeps the rows. */
  readonly hasLoaded = this.loadedOnce.asReadonly();
  readonly loadError = this.problem.asReadonly();

  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private isWatched = false;

  constructor(private readonly source: WatchedRows<Row>) {
    onIdentityChange(() => this.stopLoading());
  }

  /** Loads now, then every WATCH_POLL_MS while a row is unfinished, until the page is gone. The router destroys a
   *  page before it creates the next, so one watches at a time. */
  watch(destroyRef: DestroyRef): void {
    this.isWatched = true;
    destroyRef.onDestroy(() => {
      this.isWatched = false;
      this.stopLoading();
    });
    this.reload();
  }

  reload(): void {
    this.problem.set(null);
    this.load();
  }

  load(): void {
    if (!this.isWatched) return;
    this.stopLoading();
    this.loads.run(
      this.source.list(),
      (fresh) => {
        const before = this.rows();
        this.rows.set(fresh);
        this.loadedOnce.set(true);
        this.finishLoad(null);
        this.source.adopted?.(before, fresh);
      },
      (error) => this.finishLoad(parseProblem(error as HttpErrorResponse)),
    );
  }

  /** For a change made to `rows`: a load still on its way may have been read before it, so a new one replaces it. */
  followChange(): void {
    if (this.loads.isOut() || this.problem() !== null) this.load();
    else this.schedulePoll();
  }

  private finishLoad(problem: Problem | null): void {
    this.problem.set(problem);
    this.schedulePoll();
  }

  private schedulePoll(): void {
    this.stopLoading();
    if (!this.isWatched || !this.rows().some((row) => this.source.isUnfinished(row))) return;
    this.pollTimer = setTimeout(() => this.load(), WATCH_POLL_MS);
  }

  private stopLoading(): void {
    if (this.pollTimer !== null) clearTimeout(this.pollTimer);
    this.pollTimer = null;
    this.loads.forget();
  }
}
