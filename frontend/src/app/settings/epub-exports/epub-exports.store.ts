import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, inject } from '@angular/core';
import { Subject, from, map, takeUntil } from 'rxjs';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { filenameFromContentDisposition, saveAs } from '../../core/download/save-as';
import { Problem, parseProblem, parseProblemAsync } from '../../core/problem';
import { EpubExportDto, EpubExportsApi } from '../../reader/export/epub-exports-api';
import { toggled } from '../../core/toggled-set';
import { WatchedList } from '../watched-list';

const NOT_FOUND = 404;
const CONFLICT = 409;

@Injectable({ providedIn: 'root' })
export class EpubExportsStore {
  private readonly api = inject(EpubExportsApi);

  private readonly list = new WatchedList<EpubExportDto>({
    list: () => this.api.list().pipe(map(({ exports }) => exports)),
    isUnfinished: ({ status }) => status === 'queued' || status === 'preparing',
  });
  private readonly deleting = accountSignal<ReadonlySet<number>>(new Set());
  private readonly working = accountSignal<ReadonlySet<number>>(new Set());
  private readonly actionProblem = accountSignal<Problem | null>(null);
  private readonly accountLeft = new Subject<void>();

  readonly exports = computed(() =>
    this.list.rows().filter((entry) => !this.deleting().has(entry.id)),
  );
  /** The exports with a download or a retry out. */
  readonly busyIds = this.working.asReadonly();
  readonly hasLoaded = this.list.hasLoaded;
  readonly loadError = this.list.loadError;
  readonly actionError = this.actionProblem.asReadonly();

  constructor() {
    onIdentityChange(() => this.accountLeft.next());
  }

  watch(destroyRef: DestroyRef): void {
    this.actionProblem.set(null);
    this.list.watch(destroyRef);
  }

  reload(): void {
    this.list.reload();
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
          this.list.rows.update((entries) =>
            entries.map((entry) => (entry.id === id ? retried : entry)),
          );
          this.list.followChange();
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
    if (error.status === NOT_FOUND || error.status === CONFLICT) this.list.load();
    if (error.status === CONFLICT) return;
    from(parseProblemAsync(error))
      .pipe(takeUntil(this.accountLeft))
      .subscribe((problem) => this.actionProblem.set(problem));
  }

  private forget(id: number): void {
    this.list.rows.update((entries) => entries.filter((entry) => entry.id !== id));
    this.deleting.update((ids) => toggled(ids, id));
    this.list.followChange();
  }
}
