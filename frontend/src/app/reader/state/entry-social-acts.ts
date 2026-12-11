import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { EMPTY, Observable } from 'rxjs';
import { subscribeUntilSettled } from '../../core/rx/settled';
import { parseProblem } from '../../core/problem';
import { SocialPostApi, VoteAnswer } from '../social-post-api';
import { VoteValue } from '../vote-pill/vote';
import { EntryDto } from '../models';
import { RowPatch } from './in-flight-patches';
import { buildLikePatch, buildVotePatch } from './optimistic-patches';
import { ActOutcome, EntryRowCache } from './entry-row-cache';

/** A like or a vote: what shows at once, its request, and what its answer lays over the entry and its copies. */
interface LikeAct<T> {
  readonly patch: RowPatch;
  readonly request: () => Observable<T>;
  readonly adopt: (row: EntryDto, answer: T) => EntryDto;
}

const LIKE_FIELDS: (keyof RowPatch)[] = ['social', 'isLiked', 'myVote'];

/** Likes and votes on the cached rows, and what the network reports about them. */
@Injectable({ providedIn: 'root' })
export class EntrySocialActs {
  private readonly rows = inject(EntryRowCache);
  private readonly socialPosts = inject(SocialPostApi);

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
    this.rows.patch(this.rows.collectIdsWithCopies(entryId), (entry) =>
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

  /** Dropped while any like or vote of the entry is on the wire, so the two never race over its liked state. */
  private runLikeAct<T>(entry: EntryDto, act: LikeAct<T>, outcome: ActOutcome): Observable<void> {
    if (this.rows.isOnTheWire(entry.id, ...LIKE_FIELDS)) return EMPTY;
    outcome.onStarted?.();
    return subscribeUntilSettled(this.rows.patchOptimistically(entry, act.patch, act.request()), {
      next: (answer) => {
        this.rows.patchCopies(entry, (row) => act.adopt(row, answer));
        outcome.onSaved?.();
      },
      error: (error: HttpErrorResponse) => outcome.onFailed(parseProblem(error)),
    });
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
    this.rows.patchCopies(entry, (row) =>
      row.discussionHomeUrl === null ? { ...row, discussionHomeUrl: homeUrl } : row,
    );
  }

  private adoptReported(
    entryId: number,
    field: keyof RowPatch,
    adopt: (entry: EntryDto) => EntryDto,
  ): void {
    for (const id of this.rows.collectIdsWithCopies(entryId)) {
      if (!this.rows.isOnTheWire(id, field)) this.rows.patch([id], adopt);
    }
  }
}
