import { HttpErrorResponse } from '@angular/common/http';
import { Observable, catchError, map, tap, throwError } from 'rxjs';
import { Injectable, computed, effect, inject, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { TranslocoService } from '@jsverse/transloco';
import { EntryActionHandler } from '../entry/entry-actions/entry-action-handler';
import { StateSaveOutcome } from '../state/entries.store';
import { EntryRowCache, StateActOutcome } from '../state/entry-row-cache';
import { EntrySocialActs } from '../state/entry-social-acts';
import { buildLikePatch, buildVotePatch, localStatePatch } from '../state/optimistic-patches';
import { RowPatch } from '../state/in-flight-patches';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { ReadingCounts } from '../state/reading-counts.service';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { StoryUnreadStore } from '../state/story-unread.store';
import { TrendingUnreadStore } from '../trending/trending-unread.store';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { Selection } from '../query/query';
import { MARKS, MARK_NAMES, isMark } from '../state/marks';
import { entryParam } from '../query/slug';
import { entryChangeParams } from '../query/link-param';
import { EntryDto, EntryListRowDto, EntryStatePatch } from '../models';
import { isEntryLiked } from '../entry-social';
import { ToastService } from '../../shared/toast/toast.service';
import { PageArticleSwap } from './page-article-swap.service';
import { ReaderRouteState } from './reader-route-state.service';
import { ArticlePostActions } from '../article/post-actions/article-post-actions.service';
import { SOCIAL_NETWORK_NAMES } from '../../core/social-network';
import { RemovedPost, RemovedPosts } from '../removed-posts.service';
import { VoteValue } from '../vote-pill/vote';
import { injectListOnScreen } from './list-cover';
import { ListContext } from '../state/list-context';
import { LabelsStore } from '../labels/labels.store';
import { LabelPill } from '../labels/labels.models';
import { isCollectionSelection } from '../labels/label-folder';
import { LabelChange, withLabelChange } from '../state/in-flight-label-changes';
import { Problem, parseProblem } from '../../core/problem';
import { ReaderApi } from '../reader-api';

/** A row's or the open article's actions, on the list on screen they belong to (#2329). */
@Injectable()
export class EntryStateActions implements EntryActionHandler {
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly list = injectListOnScreen();
  private readonly rows = inject(EntryRowCache);
  private readonly socialActs = inject(EntrySocialActs);
  private readonly api = inject(ReaderApi);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly savedSearches = inject(SavedSearchesStore);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly trendingUnread = inject(TrendingUnreadStore);
  private readonly storyUnread = inject(StoryUnreadStore);
  private readonly labels = inject(LabelsStore);
  private readonly routeState = inject(ReaderRouteState);
  private readonly pageSwap = inject(PageArticleSwap);
  private readonly toast = inject(ToastService);
  private readonly postActions = inject(ArticlePostActions);
  private readonly transloco = inject(TranslocoService);
  private readonly openVotableId = computed(() => {
    const entry = this.routeState.openEntry();
    return entry !== null && entry.myVote !== null ? entry.id : null;
  });

  private readonly viewedOnOpen = new Set<number>();
  private readonly toastFailure = {
    onFailed: (problem: Problem) => this.toast.showProblem(problem),
  };

  constructor() {
    // Once per session, even when the PATCH fails and rolls back.
    effect(() => {
      if (this.routeState.openEntryId() === null) return;
      untracked(() => {
        const entry = this.routeState.openEntry();
        if (!entry || entry.isViewed || this.viewedOnOpen.has(entry.id)) return;
        this.viewedOnOpen.add(entry.id);
        this.markOpenedViewed(entry);
      });
    });
    effect(() => {
      if (this.openVotableId() === null) return;
      untracked(() => {
        const entry = this.routeState.openEntry();
        if (entry !== null) this.socialActs.refreshVote(entry);
      });
    });
    inject(RemovedPosts)
      .removed$.pipe(takeUntilDestroyed())
      .subscribe((removed) => this.dropRemovedPost(removed));
  }

  favorite(entry: EntryDto): void {
    this.saveState(
      entry,
      { isFavorite: !entry.isFavorite },
      { onSaved: () => this.labels.reload() },
    );
  }

  like(entry: EntryDto): Observable<void> {
    const isLiked = !isEntryLiked(entry);
    const move = this.buildMarkMove(entry, buildLikePatch(entry, isLiked), this.toastFailure);
    return this.socialActs.setLiked(entry, isLiked, move);
  }

  vote(entry: EntryDto, to: VoteValue): Observable<void> {
    return this.socialActs.setVote(
      entry,
      to,
      this.buildMarkMove(entry, buildVotePatch(to), this.toastFailure),
    );
  }

  keep(entry: EntryDto): void {
    this.saveState(entry, { isKept: !entry.isKept }, { onSaved: () => this.labels.reload() });
  }

  share(entry: EntryDto): void {
    const patch = { isShared: true };
    this.list().entries.setStateQuietly(entry.id, patch, this.buildMarkMove(entry, patch, {}));
  }

  unshare(entry: EntryDto): void {
    this.saveState(entry, { isShared: false }, {});
  }

  /** Ticking also reads the entry; un-ticking lets a later reopen mark it viewed again. */
  toggleRead(entry: EntryDto): void {
    const viewed = !entry.isViewed;
    if (!viewed) this.viewedOnOpen.delete(entry.id);
    this.saveState(entry, { isViewed: viewed }, viewed ? this.viewOptimistically(entry) : {});
  }

  open(entry: EntryListRowDto): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: entryChangeParams(entryParam(entry.id, entry.title)),
      queryParamsHandling: 'merge',
    });
  }

  deletePost(entry: EntryDto): void {
    this.postActions.deletePost(entry).subscribe(() => this.leaveGonePost(entry.id));
  }

  closeEntry(): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: entryChangeParams(null),
      queryParamsHandling: 'merge',
    });
  }

  attachLabel(entry: EntryDto, label: LabelPill): void {
    this.changeLabel(entry, { entryId: entry.id, label, attached: true }, () =>
      this.rows.attachLabel(entry.id, label, this.labels.attach(entry.id, label.id)),
    );
  }

  detachLabel(entry: EntryDto, label: LabelPill): void {
    this.changeLabel(entry, { entryId: entry.id, label, attached: false }, () =>
      this.rows.detachLabel(entry.id, label, this.labels.detach(entry.id, label.id)),
    );
  }

  createLabel(entry: EntryDto, name: string): Observable<void> {
    return this.labels.create(name).pipe(
      catchError((error: HttpErrorResponse) => throwError(() => parseProblem(error))),
      tap((label) => this.attachLabel(entry, label)),
      map(() => undefined),
    );
  }

  readonly openOriginal = (entry: EntryDto): void => {
    if (entry.isViewed) return;
    this.markOpenedViewed(entry);
  };

  /** Moves the entry's counts and its place in the view on screen from what it shows to what `patch` makes of it,
   *  each time the change goes out; a failure takes both back. */
  private buildMarkMove(
    entry: EntryDto,
    patch: RowPatch,
    outcome: StateSaveOutcome,
  ): StateActOutcome {
    const changed = { ...entry, ...patch };
    const moves = MARK_NAMES.map((mark) => ({
      mark,
      by: Number(MARKS[mark](changed)) - Number(MARKS[mark](entry)),
    })).filter((move) => move.by !== 0);
    const bump = (sign: 1 | -1) =>
      moves.forEach((move) => this.subscriptions.bumpCount(move.mark, sign * move.by));
    const list = this.list();
    const kind = list.selection().kind;
    const leaves = isMark(kind) && MARKS[kind](entry) && !MARKS[kind](changed);
    return {
      onStarted: () => {
        bump(1);
        if (leaves) list.markLeaving(entry.id);
        outcome.onStarted?.();
      },
      onSaved: outcome.onSaved,
      onDeleted: outcome.onDeleted,
      onFailed: (problem) => {
        bump(-1);
        if (leaves) list.stayInList(entry.id);
        outcome.onFailed?.(problem);
      },
    };
  }

  /** The gone post's row leaves the list as an excluded one does; its open article closes. */
  private leaveGonePost(id: number): void {
    this.list().markLeaving(id);
    if (this.routeState.openEntryId() === id) this.closeEntry();
    this.readingCounts.reload();
  }

  /** The article is gone with its last mark, yet stays readable as the page it was saved from. */
  private leaveDeleted(entry: EntryDto): void {
    if (this.routeState.openEntryId() === entry.id) {
      this.pageSwap.showPageOf(entry, () => this.closeEntry());
    }
    this.list().markLeaving(entry.id);
    this.readingCounts.reload();
  }

  private dropRemovedPost({ id, network }: RemovedPost): void {
    this.toast.show({
      message: this.transloco.translate('reader.postDeletedThere', {
        network: SOCIAL_NETWORK_NAMES[network],
      }),
    });
    this.leaveGonePost(id);
  }

  private markOpenedViewed(entry: EntryDto): void {
    this.saveState(entry, { isViewed: true }, this.viewOptimistically(entry));
  }

  /** Viewing a visible entry reads it too: read it now, recount once saved, put it back if the save fails. */
  private viewOptimistically(entry: EntryDto): StateSaveOutcome {
    if (entry.isHidden) return {};
    this.subscriptions.markArticleRead(entry);
    this.savedSearches.markEntryRead(entry.id);
    this.storyUnread.markEntriesRead([entry.id]);
    return {
      onSaved: () => {
        this.storyUnread.confirmEntriesRead([entry.id]);
        this.readingCounts.reload();
        this.followedStories.recountUnread();
        this.trendingUnread.recountUnread();
      },
      onFailed: () => {
        this.subscriptions.markArticleUnread(entry);
        this.savedSearches.markEntryUnread(entry.id);
        this.storyUnread.markEntryUnread(entry.id);
      },
    };
  }

  /** Judged on the row as shown, not the caller's copy, which a menu may have held since it opened: a change it
   *  already shows is dropped. After a failure the row is judged as the rollback left it, other changes included. */
  private changeLabel(entry: EntryDto, change: LabelChange, save: () => Observable<unknown>): void {
    const shown = this.rows.entry(entry.id) ?? entry;
    const changed = withLabelChange(shown, change);
    if (changed === shown) return;
    const list = this.list();
    moveWithLabels(list, shown, changed);
    save().subscribe({
      next: () => this.labels.reload(),
      error: (error: HttpErrorResponse) => {
        const rolledBack = this.rows.entry(entry.id) ?? shown;
        moveWithLabels(list, withLabelChange(rolledBack, change), rolledBack);
        this.toast.showProblem(parseProblem(error));
      },
    });
  }

  private saveState(entry: EntryDto, patch: EntryStatePatch, outcome: StateSaveOutcome): void {
    const local = localStatePatch(patch);
    const saved = local.isHidden === true ? this.withFoldedSharesRead(entry, outcome) : outcome;
    const leavingWhenDeleted = { ...saved, onDeleted: () => this.leaveDeleted(entry) };
    this.list().entries.setState(
      entry.id,
      patch,
      this.buildMarkMove(entry, local, leavingWhenDeleted),
    );
  }

  private withFoldedSharesRead(entry: EntryDto, outcome: StateSaveOutcome): StateSaveOutcome {
    return {
      ...outcome,
      onSaved: () => {
        outcome.onSaved?.();
        this.readFoldedShares(entry);
      },
    };
  }

  /** The posts folded under a read row are read with it (#2698). */
  private readFoldedShares(entry: EntryDto): void {
    const ids = (entry.foldedShares ?? [])
      .filter((share) => !share.isHidden)
      .map((share) => share.id);
    if (ids.length === 0) return;
    this.api.markEntriesRead(ids).subscribe({
      next: () => {
        this.storyUnread.markEntriesReadConfirmed(ids);
        this.rows.markHiddenLocally(ids);
        this.readingCounts.reload();
        this.followedStories.recountUnread();
        this.trendingUnread.recountUnread();
      },
      error: (error: HttpErrorResponse) => this.toast.showProblem(parseProblem(error)),
    });
  }
}

/** Takes the row out of `list`, or brings it back, when its new labels change whether it belongs there. */
function moveWithLabels(list: ListContext, before: EntryDto, after: EntryDto): void {
  const belonged = belongsInCollection(list.selection(), before);
  const belongs = belongsInCollection(list.selection(), after);
  if (belonged && !belongs) list.markLeaving(after.id);
  if (!belonged && belongs) list.stayInList(after.id);
}

/** Whether a Favorites, Kept or Labels list holds the entry, by its mark and its labels; true for any other list. */
function belongsInCollection(selection: Selection, entry: EntryDto): boolean {
  if (!isCollectionSelection(selection)) return true;
  if (isMark(selection.kind) && !MARKS[selection.kind](entry)) return false;
  if (selection.label === undefined) return selection.kind !== 'labeled' || entry.labels.length > 0;
  if (selection.label === 'unlabeled') return entry.labels.length === 0;
  return entry.labels.some((label) => label.id === selection.label);
}
