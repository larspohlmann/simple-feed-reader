import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Observable, Subject, map, tap } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { Problem, parseProblem } from '../../core/problem';
import { reloadAfter } from '../feeds/manage/reload-after';
import { EntryDto } from '../models';
import { EntryRowCache } from '../state/entry-row-cache';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { sortByPosition } from './label-order';
import { LabelsApi } from './labels.api';
import {
  LabelChange,
  LabelCollection,
  LabelPill,
  LabelPositions,
  LabelTally,
  UnlabeledTally,
} from './labels.models';

const NO_UNLABELED: UnlabeledTally = { favoriteCount: 0, keptCount: 0 };

/** An unread count moved ahead of the server; its request must report how it ended. */
export interface UnreadMove {
  onSaved(): void;
  onFailed(): void;
}

/** The reader's labels, in the order of Labels, with how many posts each sorts, how many favorites and kept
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
  private readonly storedUnreadLabeledCount = signal(0);
  private readonly unsavedMoves = new Set<UnreadMove>();
  /** Whether a caller still waits for tallies counted after every unsaved move. */
  private recountIsDue = false;

  private readonly hasLoaded = signal(false);
  private readonly removed = new Subject<number>();
  private readonly loadError = signal<Problem | null>(null);

  /** The id of a label just deleted on the server, while the rows on screen still carry it. */
  readonly removed$ = this.removed.asObservable();
  readonly loaded = this.hasLoaded.asReadonly();
  readonly labels = computed(() => sortByPosition(this.storedLabels(), 'labeled'));
  /** Why the last load failed; null while one is out and once one has succeeded. */
  readonly error = this.loadError.asReadonly();
  readonly unlabeled = this.storedUnlabeled.asReadonly();
  readonly labeledCount = this.storedLabeledCount.asReadonly();
  readonly unreadLabeledCount = this.storedUnreadLabeledCount.asReadonly();
  readonly order = computed<ReadonlyMap<number, number>>(
    () => new Map(this.labels().map((label, index) => [label.id, index])),
  );

  private readonly labelsById = computed(
    () => new Map(this.storedLabels().map((label) => [label.id, label])),
  );

  constructor() {
    onIdentityChange(() => {
      this.loads.forget();
      this.storedLabels.set([]);
      this.storedUnlabeled.set(NO_UNLABELED);
      this.storedLabeledCount.set(0);
      this.storedUnreadLabeledCount.set(0);
      this.unsavedMoves.clear();
      this.recountIsDue = false;
      this.hasLoaded.set(false);
      this.loadError.set(null);
    });
  }

  byId(id: number): LabelTally | null {
    return this.labelsById().get(id) ?? null;
  }

  /** Waits for the last unsaved move; only the first tallies are asked for at once, and then again after it. */
  reload(): void {
    this.recountIsDue = true;
    if (this.unsavedMoves.size === 0 || !this.hasLoaded()) this.load();
  }

  /** Asks at most once per freshness window (#708), and not while tallies or a move are out. An answer a move
   *  crosses is let go until the next window, unless it is the first. */
  reloadIfStale(): void {
    if (this.unsavedMoves.size === 0 && this.loads.isStale()) this.load();
  }

  private load(): void {
    this.loadError.set(null);
    this.loads.run(
      this.api.tallies(),
      (response) => {
        this.recountIsDue = this.unsavedMoves.size > 0;
        this.storedLabels.set([...response.labels]);
        this.storedUnlabeled.set(response.unlabeled);
        this.storedLabeledCount.set(response.labeledCount);
        this.storedUnreadLabeledCount.set(response.unreadLabeledCount);
        this.hasLoaded.set(true);
      },
      (error) => {
        this.recountIsDue = this.unsavedMoves.size > 0;
        this.loadError.set(parseProblem(error as HttpErrorResponse));
      },
    );
  }

  /** Lists the new label at once with no posts counted; an attach that follows reloads the tallies. */
  create(name: string): Observable<LabelPill> {
    return this.api.create(name).pipe(tap((label) => this.adoptCreated(label)));
  }

  /** Shows the new order at once; the reload after the PATCH, failed or not, restores what the server kept. */
  reorder(collection: LabelCollection, labelIds: number[]): void {
    this.loads.supersede();
    this.storedLabels.update((labels) =>
      labels.map((label) => ({
        ...label,
        positions: { ...label.positions, [collection]: labelIds.indexOf(label.id) },
      })),
    );
    reloadAfter(this.api.reorder(collection, labelIds), () => this.reload());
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

  /** Moves the unread counts at once from what `before` adds to them to what `after` does. Tallies asked for
   *  before may or may not know of it, so they are cancelled; the first ones are asked for again instead. */
  moveUnread(before: EntryDto, after: EntryDto): UnreadMove {
    const left = unreadLabelIds(before);
    const joined = unreadLabelIds(after);
    if (this.loads.isOut()) {
      if (this.hasLoaded()) this.loads.supersede();
      else this.recountIsDue = true;
    }
    this.shiftUnread(left, joined);
    const move: UnreadMove = {
      onSaved: () => {
        if (this.unsavedMoves.delete(move)) this.recountIfDue();
      },
      onFailed: () => {
        if (!this.unsavedMoves.delete(move)) return;
        this.shiftUnread(joined, left);
        if (left.size + joined.size > 0) this.recountIsDue = true;
        this.recountIfDue();
      },
    };
    this.unsavedMoves.add(move);
    return move;
  }

  /** Drops the badge of one label, or of all of them, and the answer on the wire too: it was counted before. */
  markListRead(labelId?: number): void {
    this.loads.supersede();
    this.storedLabels.update((labels) =>
      labels.map((label) =>
        labelId === undefined || label.id === labelId ? { ...label, unreadCount: 0 } : label,
      ),
    );
    if (labelId === undefined) this.storedUnreadLabeledCount.set(0);
  }

  private recountIfDue(): void {
    if (this.unsavedMoves.size === 0 && this.recountIsDue) this.load();
  }

  private shiftUnread(left: ReadonlySet<number>, joined: ReadonlySet<number>): void {
    if (left.size + joined.size === 0) return;
    this.storedLabels.update((labels) =>
      labels.map((label) => {
        const by = Number(joined.has(label.id)) - Number(left.has(label.id));
        return by === 0 ? label : { ...label, unreadCount: Math.max(0, label.unreadCount + by) };
      }),
    );
    const by = Number(joined.size > 0) - Number(left.size > 0);
    this.storedUnreadLabeledCount.update((count) => Math.max(0, count + by));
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
      unreadCount: 0,
      ruleCount: 0,
      positions: lastPositions(this.storedLabels()),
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

function lastPositions(labels: readonly LabelTally[]): LabelPositions {
  const last = Math.max(-1, ...labels.flatMap((label) => Object.values(label.positions))) + 1;
  return { labeled: last, favorites: last, kept: last };
}

/** The labels whose unread count the entry is part of. */
function unreadLabelIds(entry: EntryDto): ReadonlySet<number> {
  return new Set(entry.isHidden ? [] : entry.labels.map((label) => label.id));
}
