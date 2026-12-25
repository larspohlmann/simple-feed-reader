import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, inject } from '@angular/core';
import { Subject, from, takeUntil } from 'rxjs';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { filenameFromContentDisposition, saveAs } from '../../core/download/save-as';
import { Problem, parseProblem, parseProblemAsync } from '../../core/problem';
import { EpubExportDto, EpubExportsApi } from '../../reader/export/epub-exports-api';
import { StaleGatedLoad } from '../../reader/state/stale-gated-load';
import { toggled } from '../../core/toggled-set';

export const EXPORT_POLL_MS = 5000;

const NOT_FOUND = 404;
const CONFLICT = 409;

@Injectable({ providedIn: 'root' })
export class EpubExportsStore {
  private readonly api = inject(EpubExportsApi);

  private readonly listed = accountSignal<EpubExportDto[]>([]);
  private readonly deleting = accountSignal<ReadonlySet<number>>(new Set());
  private readonly working = accountSignal<ReadonlySet<number>>(new Set());
  private readonly loadedOnce = accountSignal(false);
  private readonly loadProblem = accountSignal<Problem | null>(null);
  private readonly actionProblem = accountSignal<Problem | null>(null);
  private readonly loads = new StaleGatedLoad();
  private readonly accountLeft = new Subject<void>();

  readonly exports = computed(() =>
    this.listed().filter((entry) => !this.deleting().has(entry.id)),
  );
  /** The exports with a download or a retry out. */
  readonly busyIds = this.working.asReadonly();
  readonly hasLoaded = this.loadedOnce.asReadonly();
  readonly loadError = this.loadProblem.asReadonly();
  readonly actionError = this.actionProblem.asReadonly();

  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private isWatched = false;

  constructor() {
    onIdentityChange(() => {
      this.accountLeft.next();
      this.stopLoading();
    });
  }

  /** Loads now, then every EXPORT_POLL_MS while an export is unfinished, until the page is gone. */
  watch(destroyRef: DestroyRef): void {
    this.isWatched = true;
    this.loadProblem.set(null);
    this.actionProblem.set(null);
    destroyRef.onDestroy(() => {
      this.isWatched = false;
      this.stopLoading();
    });
    this.load();
  }

  reload(): void {
    this.loadProblem.set(null);
    this.load();
  }

  remove(id: number): void {
    this.actionProblem.set(null);
    this.deleting.update((ids) => toggled(ids, id));
    this.api
      .remove(id)
      .pipe(takeUntil(this.accountLeft))
      .subscribe({
        next: () => this.forget(id),
        error: (error: HttpErrorResponse) => {
          if (error.status === NOT_FOUND) {
            this.forget(id);
            return;
          }
          this.deleting.update((ids) => toggled(ids, id));
          this.actionProblem.set(parseProblem(error));
        },
      });
  }

  retry(id: number): void {
    if (!this.startWork(id)) return;
    this.api
      .retry(id)
      .pipe(takeUntil(this.accountLeft))
      .subscribe({
        next: ({ export: retried }) => {
          this.finishWork(id);
          this.listed.update((entries) =>
            entries.map((entry) => (entry.id === id ? retried : entry)),
          );
          this.followChange();
        },
        error: (error: HttpErrorResponse) => this.showRefusal(id, error),
      });
  }

  download(id: number): void {
    if (!this.startWork(id)) return;
    this.api
      .download(id)
      .pipe(takeUntil(this.accountLeft))
      .subscribe({
        next: ({ body, headers }) => {
          this.finishWork(id);
          if (body === null) return;
          const disposition = headers.get('Content-Disposition');
          saveAs(body, filenameFromContentDisposition(disposition, 'book.epub'));
        },
        error: (error: HttpErrorResponse) => this.showRefusal(id, error),
      });
  }

  private startWork(id: number): boolean {
    if (this.working().has(id)) return false;
    this.actionProblem.set(null);
    this.working.update((ids) => toggled(ids, id));
    return true;
  }

  private finishWork(id: number): void {
    this.working.update((ids) => toggled(ids, id));
  }

  /** A 404 or 409 says the row is out of date; a 409 needs no message, as the fresh row says it. */
  private showRefusal(id: number, error: HttpErrorResponse): void {
    this.finishWork(id);
    if (error.status === NOT_FOUND || error.status === CONFLICT) this.load();
    if (error.status === CONFLICT) return;
    from(parseProblemAsync(error))
      .pipe(takeUntil(this.accountLeft))
      .subscribe((problem) => this.actionProblem.set(problem));
  }

  private forget(id: number): void {
    this.listed.update((entries) => entries.filter((entry) => entry.id !== id));
    this.deleting.update((ids) => toggled(ids, id));
    this.followChange();
  }

  /** A load still on its way may have been read before the change, so a new one replaces it. */
  private followChange(): void {
    if (this.loads.isOut() || this.loadProblem() !== null) this.load();
    else this.schedulePoll();
  }

  private load(): void {
    if (!this.isWatched) return;
    this.stopLoading();
    this.loads.run(
      this.api.list(),
      ({ exports }) => {
        this.listed.set(exports);
        this.loadedOnce.set(true);
        this.finishLoad(null);
      },
      (error) => this.finishLoad(parseProblem(error as HttpErrorResponse)),
    );
  }

  private finishLoad(problem: Problem | null): void {
    this.loadProblem.set(problem);
    this.schedulePoll();
  }

  private schedulePoll(): void {
    this.clearPoll();
    const isUnfinished = this.listed().some(
      (entry) => entry.status === 'queued' || entry.status === 'preparing',
    );
    if (!this.isWatched || !isUnfinished) return;
    this.pollTimer = setTimeout(() => this.load(), EXPORT_POLL_MS);
  }

  private clearPoll(): void {
    if (this.pollTimer !== null) clearTimeout(this.pollTimer);
    this.pollTimer = null;
  }

  private stopLoading(): void {
    this.clearPoll();
    this.loads.forget();
  }
}
