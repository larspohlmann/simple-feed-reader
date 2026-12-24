import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Observable, Subject, map, tap } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { Problem, parseProblem } from '../../core/problem';
import { reloadAfter } from '../feeds/manage/reload-after';
import { EntryRowCache } from '../state/entry-row-cache';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { LabelsApi } from './labels.api';
import { LabelChange, LabelPill, LabelTally, UnlabeledTally } from './labels.models';

const NO_UNLABELED: UnlabeledTally = { favoriteCount: 0, keptCount: 0 };

/** The reader's labels, in the reader's order, with how many posts each sorts, how many favorites and kept
 *  posts carry none, and how many articles carry any.
 *  Every change to a label reloads the tallies (a new one through the attach that follows it) and reaches the rows
 *  on screen; a row's own labels change through `EntryActionHandler`. */
@Injectable({ providedIn: 'root' })
export class LabelsStore {
  private readonly api = inject(LabelsApi);
  private readonly rows = inject(EntryRowCache);
  private readonly loads = new StaleGatedLoad();
  private readonly storedLabels = signal<LabelTally[]>([]);
  private readonly storedUnlabeled = signal<UnlabeledTally>(NO_UNLABELED);
  private readonly storedLabeledCount = signal(0);

  private readonly hasLoaded = signal(false);
  private readonly removed = new Subject<number>();
  private readonly loadError = signal<Problem | null>(null);

  /** The id of a label just deleted on the server, while the rows on screen still carry it. */
  readonly removed$ = this.removed.asObservable();
  readonly loaded = this.hasLoaded.asReadonly();
  readonly labels = this.storedLabels.asReadonly();
  /** Why the last load failed; null while one is out and once one has succeeded. */
  readonly error = this.loadError.asReadonly();
  readonly unlabeled = this.storedUnlabeled.asReadonly();
  readonly labeledCount = this.storedLabeledCount.asReadonly();
  readonly order = computed<ReadonlyMap<number, number>>(
    () => new Map(this.storedLabels().map((label, index) => [label.id, index])),
  );

  constructor() {
    onIdentityChange(() => {
      this.loads.forget();
      this.storedLabels.set([]);
      this.storedUnlabeled.set(NO_UNLABELED);
      this.storedLabeledCount.set(0);
      this.hasLoaded.set(false);
      this.loadError.set(null);
    });
  }

  reload(): void {
    this.loadError.set(null);
    this.loads.run(
      this.api.tallies(),
      (response) => {
        this.storedLabels.set([...response.labels]);
        this.storedUnlabeled.set(response.unlabeled);
        this.storedLabeledCount.set(response.labeledCount);
        this.hasLoaded.set(true);
      },
      (error) => this.loadError.set(parseProblem(error as HttpErrorResponse)),
    );
  }

  /** The counts poll's reload (#708), inside the freshness window and with nothing out a no-op. */
  reloadIfStale(): void {
    if (this.loads.isStale()) this.reload();
  }

  /** Lists the new label at once with no posts counted; an attach that follows reloads the tallies. */
  create(name: string): Observable<LabelPill> {
    return this.api.create(name).pipe(tap((label) => this.adoptCreated(label)));
  }

  /** Shows the new order at once; the reload after the PATCH, failed or not, restores what the server kept. */
  reorder(labelIds: number[]): void {
    this.loads.supersede();
    const byId = new Map(this.storedLabels().map((label) => [label.id, label]));
    this.storedLabels.set(
      labelIds.flatMap((id) => {
        const label = byId.get(id);
        return label === undefined ? [] : [label];
      }),
    );
    reloadAfter(this.api.reorder(labelIds), () => this.reload());
  }

  edit(id: number, change: LabelChange): Observable<void> {
    return this.thenReload(
      this.api.update(id, change).pipe(tap((label) => this.rows.restyleLabelLocally(label))),
    );
  }

  remove(id: number): Observable<void> {
    return this.thenReload(
      this.api.remove(id).pipe(
        tap(() => {
          this.removed.next(id);
          this.rows.dropLabelLocally(id);
        }),
      ),
    );
  }

  attach(entryId: number, labelId: number): Observable<void> {
    return this.api.attach(entryId, labelId);
  }

  detach(entryId: number, labelId: number): Observable<number[]> {
    return this.api.detach(entryId, labelId);
  }

  /** Tallies on their way may have been read before the label was there, so they are asked for again. */
  private adoptCreated(pill: LabelPill): void {
    if (!this.storedLabels().some((label) => label.id === pill.id)) this.listUncounted(pill);
    if (this.loads.isOut()) this.reload();
  }

  private listUncounted(pill: LabelPill): void {
    const label: LabelTally = {
      ...pill,
      favoriteCount: 0,
      keptCount: 0,
      articleCount: 0,
      ruleCount: 0,
    };
    this.storedLabels.update((labels) => [...labels, label]);
  }

  private thenReload(write: Observable<unknown>): Observable<void> {
    return write.pipe(
      tap(() => this.reload()),
      map(() => undefined),
    );
  }
}
