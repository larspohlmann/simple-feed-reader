import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, Signal, WritableSignal, inject, signal } from '@angular/core';
import { EMPTY, Observable, Subject, finalize, tap } from 'rxjs';
import { subscribeUntilSettled } from '../../core/rx/settled';
import { Problem, parseProblem } from '../../core/problem';
import { onIdentityChange } from '../../core/auth/session-identity';
import { ReaderApi } from '../reader-api';
import { SocialPostApi, VoteAnswer } from '../social-post-api';
import { VoteValue } from '../vote-pill/vote';
import { EntryDto, EntryListRowDto, EntryStateDto, EntryStatePatch } from '../models';
import { LabelPill, toLabelPill } from '../labels/labels.models';
import { CompletedEntryDto, withCompleted } from './completed-entry';
import { InFlightPatches, RowPatch, valuesBefore } from './in-flight-patches';
import {
  buildLikePatch,
  buildSharedPatch,
  buildVotePatch,
  localStatePatch,
} from './optimistic-patches';
import {
  InFlightLabelChanges,
  LabelChange,
  reversedLabelChange,
  withLabelChange,
} from './in-flight-label-changes';
import { HeldItem, heldItem } from './held-item';
import { pickEntryState, withAdoptedState, withHeldState } from './entry-state';
import { ListItem } from './list-item';
import { collectCopyIds, collectIdsWithCopies, findCopies } from './item-copies';
import { ChangedSince, LocalStateChanges } from './local-state-changes';

/** What the caller of a row change hears: each attempt that goes on the wire (a dropped one never does), a retry's
 *  included; its save; and why it failed, once the row is rolled back. */
export interface ActOutcome {
  readonly onStarted?: () => void;
  readonly onSaved?: () => void;
  readonly onFailed: (problem: Problem) => void;
}

export interface StateActOutcome extends ActOutcome {
  readonly onDeleted?: () => void;
}

/** A like or a vote: what shows at once, its request, and what its answer lays over the entry and its copies. */
interface LikeAct<T> {
  readonly patch: RowPatch;
  readonly request: () => Observable<T>;
  readonly adopt: (row: EntryDto, answer: T) => EntryDto;
}

/** A keep or unkeep the server saved. */
export interface KeptChange {
  entryId: number;
  isKept: boolean;
}

/** Lays a `GET /api/entries/{id}` answer's state over its row. */
export type DetailStateAdopter = (entry: EntryDto) => void;

const LIKE_FIELDS: (keyof RowPatch)[] = ['social', 'isLiked', 'myVote'];

const NONE: ReadonlySet<number> = new Set();

/** Every entry the lists on screen show, once (#2329): a change to one shows in each list that holds it. A list holds
 *  the entries it shows; an entry no list holds any longer is dropped. */
@Injectable({ providedIn: 'root' })
export class EntryRowCache {
  private readonly readerApi = inject(ReaderApi);
  private readonly socialPosts = inject(SocialPostApi);
  private readonly records = new Map<number, WritableSignal<EntryDto>>();
  private readonly holds = new Map<object, ReadonlySet<number>>();
  private readonly inFlight = new InFlightPatches();
  private readonly labelsInFlight = new InFlightLabelChanges();
  private readonly localChanges = new LocalStateChanges();
  private readonly keptChangeEvents = new Subject<KeptChange>();
  readonly keptChanges: Observable<KeptChange> = this.keptChangeEvents.asObservable();

  constructor() {
    onIdentityChange(() => {
      this.inFlight.clear();
      this.labelsInFlight.clear();
      this.localChanges.clear();
    });
  }

  /** The items with their entries written over the cached ones, each change still on the wire laid back over them,
   *  so a reload of any list keeps every list's optimistic state. An entry keeps the per-user state it last had, or
   *  starts neutral and unloaded (#2779). Hold their `ids` at once. */
  cached<T extends ListItem>(items: readonly T[]): HeldItem<T>[] {
    return items.map((item) => heldItem(item, (row) => this.writeListRow(row)) as HeldItem<T>);
  }

  /** `cached` for `GET /api/entries/{id}`, whose entry carries its own state; its copies' state is left to the
   *  state call. */
  cachedDetail(entry: EntryDto, adoptState: DetailStateAdopter): HeldItem<EntryDto> {
    const [held] = this.cached([entry]);
    adoptState(entry);
    return held;
  }

  /** Taken as `GET /api/entries/{id}` goes out: lays its answered entry's state over the row, but never over a
   *  change made here since. */
  detailStateAdopter(id: number): DetailStateAdopter {
    const changedSince = this.changesSince([id]);
    return (entry) => this.adoptStates([pickEntryState(entry)], [id], changedSince);
  }

  /** For a state request about to go out: which of `ids` a local change has overtaken by the time it answers. */
  changesSince(ids: readonly number[]): ChangedSince {
    return this.localChanges.since(ids);
  }

  /** Lays the answered state over each requested row, but never over a field whose change is on the wire, nor over a
   *  row changed here since the request went out. A requested row the answer leaves out is loaded with what it has. */
  adoptStates(states: readonly EntryStateDto[], ids: readonly number[], since: ChangedSince): void {
    const answered = new Map(states.map((state) => [state.id, state]));
    this.writeStateAnswer(ids, (entry) => {
      const state = since(entry.id) ? undefined : answered.get(entry.id);
      const labelsPending = this.labelsInFlight.isPending(entry.id);
      return withAdoptedState(entry, state, (key) =>
        key === 'labels' ? labelsPending : this.inFlight.onTheWire(entry.id, key),
      );
    });
  }

  /** `holder` now holds exactly `ids`; the entries it let go of and nobody else holds are dropped. */
  hold(holder: object, ids: ReadonlySet<number>): void {
    const before = this.holds.get(holder) ?? NONE;
    this.holds.set(holder, ids);
    before.forEach((id) => {
      if (!ids.has(id)) this.dropUnlessHeld(id);
    });
  }

  release(holder: object): void {
    this.hold(holder, NONE);
    this.holds.delete(holder);
  }

  entry(id: number): EntryDto | null {
    return this.records.get(id)?.() ?? null;
  }

  /** Optimistic patch of one entry's flags; puts it back if the PATCH fails, and reports to `outcome`. */
  saveState(entryId: number, patch: EntryStatePatch, outcome: StateActOutcome): void {
    const target = this.entry(entryId);
    if (!target) return;
    outcome.onStarted?.();
    const request$ = this.readerApi.updateState(entryId, patch);
    this.optimistic(target, localStatePatch(patch), request$).subscribe({
      next: ({ state }) => {
        if (patch.isKept !== undefined) {
          this.keptChangeEvents.next({ entryId, isKept: state.isKept });
        }
        outcome.onSaved?.();
        if (state.isDeleted) outcome.onDeleted?.();
      },
      error: (error: HttpErrorResponse) => outcome.onFailed(parseProblem(error)),
    });
  }

  setLiked(entry: EntryDto, isLiked: boolean, outcome: ActOutcome): Observable<void> {
    return this.runLikeAct(
      entry,
      {
        patch: buildLikePatch(entry, isLiked),
        request: () =>
          isLiked ? this.socialPosts.like(entry.id) : this.socialPosts.unlike(entry.id),
        adopt: (row, answer) =>
          answer.likeCount === null ? row : { ...row, likeCount: answer.likeCount },
      },
      outcome,
    );
  }

  /** The label shows on the entry at once, its copies keep their own; a failure takes back this label alone. */
  attachLabel(
    entryId: number,
    label: LabelPill,
    request$: Observable<unknown>,
  ): Observable<unknown> {
    return this.changeLabel({ entryId, label, attached: true }, request$);
  }

  /** The label leaves the entry at once; a failure puts back this label alone. */
  detachLabel(
    entryId: number,
    label: LabelPill,
    request$: Observable<unknown>,
  ): Observable<unknown> {
    return this.changeLabel({ entryId, label, attached: false }, request$);
  }

  /** The vote shows at once; its score waits for the answer. */
  setVote(entry: EntryDto, to: VoteValue, outcome: ActOutcome): Observable<void> {
    if (entry.myVote === null || entry.score === null) return EMPTY;
    return this.runLikeAct(
      entry,
      {
        patch: buildVotePatch(to),
        request: () => this.socialPosts.vote(entry.id, to),
        adopt: (row, answer) => ({
          ...row,
          myVote: answer.myVote,
          score: answer.score,
          discussionHomeUrl: row.discussionHomeUrl ?? answer.discussionHomeUrl ?? null,
        }),
      },
      outcome,
    );
  }

  /** The like the network reports, laid over entries still showing `from`; a click made since wins. */
  adoptLike(entryId: number, change: { from: boolean; to: boolean }): void {
    if (change.from === change.to) return;
    this.adoptReported(entryId, 'social', (entry) =>
      entry.social?.isLiked === change.from
        ? { ...entry, social: { ...entry.social, isLiked: change.to } }
        : entry,
    );
  }

  adoptPostHomeUrl(entryId: number, homeUrl: string): void {
    this.patch(collectIdsWithCopies(this.records, [entryId]), (entry) =>
      entry.social && entry.social.homeUrl !== homeUrl
        ? { ...entry, social: { ...entry.social, homeUrl } }
        : entry,
    );
  }

  /** Asks the network for a Lemmy post's score and the account's vote on it, and adopts both; a failure is silent. */
  refreshVote(entry: EntryDto): void {
    const from = entry.myVote;
    if (from === null) return;
    this.socialPosts.fetchVote(entry.id).subscribe({
      next: (answer) => {
        this.adoptVote(entry.id, from, answer);
        this.adoptHomeUrl(entry, answer.discussionHomeUrl);
      },
      error: () => undefined,
    });
  }

  mergeCompleted(rows: CompletedEntryDto[]): void {
    const finished = new Map(rows.map((row) => [row.id, row]));
    this.patch(finished.keys(), (entry) => withCompleted(entry, finished.get(entry.id) ?? entry));
  }

  /** Restyles entries as read in every list that holds them, with no request: the caller has marked them read on
   *  the server. */
  markHiddenLocally(ids: number[]): void {
    this.patch(collectIdsWithCopies(this.records, ids), (entry) => ({ ...entry, isHidden: true }));
  }

  /** Reflects a share the server already recorded, as for a repost; no request. */
  markSharedLocally(id: number): void {
    this.patch([id], (entry) => (entry.isShared ? entry : { ...entry, isShared: true }));
  }

  /** Shows a label edited on the server with its new name, colour and icon on every row; no request. */
  restyleLabelLocally(restyled: LabelPill): void {
    this.patchLabelled(restyled.id, (labels) =>
      labels.map((label) => (label.id === restyled.id ? toLabelPill(restyled) : label)),
    );
  }

  /** Takes a label deleted on the server off every row; no request. */
  dropLabelLocally(labelId: number): void {
    this.patchLabelled(labelId, (labels) => labels.filter((label) => label.id !== labelId));
  }

  private writeListRow(row: EntryListRowDto): Signal<EntryDto> {
    const record = this.records.get(row.id);
    const entry = withHeldState(row, record?.());
    const shown = this.labelsInFlight.overlay(this.inFlight.overlay(entry));
    if (record) {
      record.set(shown);
      return record;
    }
    const created = signal(shown);
    this.records.set(entry.id, created);
    return created;
  }

  /** Dropped while any like or vote of the entry is on the wire, so the two never race over its liked state. */
  private runLikeAct<T>(entry: EntryDto, act: LikeAct<T>, outcome: ActOutcome): Observable<void> {
    if (this.inFlight.onTheWire(entry.id, ...LIKE_FIELDS)) return EMPTY;
    outcome.onStarted?.();
    return subscribeUntilSettled(this.optimistic(entry, act.patch, act.request()), {
      next: (answer) => {
        this.patch(collectCopyIds(this.records, entry), (row) => act.adopt(row, answer));
        outcome.onSaved?.();
      },
      error: (error: HttpErrorResponse) => outcome.onFailed(parseProblem(error)),
    });
  }

  private dropUnlessHeld(id: number): void {
    for (const ids of this.holds.values()) if (ids.has(id)) return;
    this.records.delete(id);
  }

  /** The vote and score the network reports, laid over entries still showing `from`; a click made since wins. */
  private adoptVote(entryId: number, from: VoteValue, reported: VoteAnswer): void {
    this.adoptReported(entryId, 'myVote', (entry) => {
      const shown = entry.myVote === reported.myVote && entry.score === reported.score;
      return entry.myVote !== from || shown
        ? entry
        : { ...entry, myVote: reported.myVote, score: reported.score };
    });
  }

  private adoptHomeUrl(entry: EntryDto, homeUrl: string | null | undefined): void {
    if (homeUrl == null) return;
    this.patch(collectCopyIds(this.records, entry), (row) =>
      row.discussionHomeUrl === null ? { ...row, discussionHomeUrl: homeUrl } : row,
    );
  }

  private adoptReported(
    entryId: number,
    field: keyof RowPatch,
    adopt: (entry: EntryDto) => EntryDto,
  ): void {
    for (const id of collectIdsWithCopies(this.records, [entryId])) {
      if (!this.inFlight.onTheWire(id, field)) this.patch([id], adopt);
    }
  }

  /** Lays `patch` over `target` until `request$` settles, and puts the old values back if it fails. What the
   *  copies of one canonical item share goes onto each of them too (#2404). */
  private optimistic<T>(target: EntryDto, patch: RowPatch, request$: Observable<T>): Observable<T> {
    const changes = [target, ...findCopies(this.records, target)].map((entry) => ({
      entry,
      patch: entry === target ? patch : buildSharedPatch(entry, patch),
    }));
    const befores = changes.map((change) => valuesBefore(change.entry, change.patch));
    const releases = changes.map((change) => this.inFlight.add(change.entry.id, change.patch));
    changes.forEach((change) =>
      this.patch([change.entry.id], (row) => ({ ...row, ...change.patch })),
    );
    return request$.pipe(
      tap({
        error: () =>
          changes.forEach((change, index) =>
            this.patch([change.entry.id], (row) => ({ ...row, ...befores[index] })),
          ),
      }),
      finalize(() => releases.forEach((release) => release())),
    );
  }

  private changeLabel(change: LabelChange, request$: Observable<unknown>): Observable<unknown> {
    const release = this.labelsInFlight.add(change);
    this.patch([change.entryId], (row) => withLabelChange(row, change));
    return request$.pipe(
      tap({
        error: () =>
          this.patch([change.entryId], (row) => withLabelChange(row, reversedLabelChange(change))),
      }),
      finalize(release),
    );
  }

  private patchLabelled(labelId: number, change: (labels: LabelPill[]) => LabelPill[]): void {
    this.patch(this.records.keys(), (entry) =>
      entry.labels.some((label) => label.id === labelId)
        ? { ...entry, labels: change(entry.labels) }
        : entry,
    );
  }

  /** Every write but a list row's and a state answer's: a change to the per-user state is counted as made here.
   *  An entry keeps its identity when `patch` hands it back, so nothing derived from it recomputes. */
  private patch(ids: Iterable<number>, patch: (entry: EntryDto) => EntryDto): void {
    for (const id of new Set(ids)) {
      const record = this.records.get(id);
      if (record) this.localChanges.write(id, record, patch);
    }
  }

  /** The one write that changes per-user state without counting it as made here. */
  private writeStateAnswer(ids: Iterable<number>, adopt: (entry: EntryDto) => EntryDto): void {
    for (const id of new Set(ids)) this.records.get(id)?.update(adopt);
  }
}
