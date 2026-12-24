import { Injectable, computed, inject } from '@angular/core';
import { wireTimestamp } from '../../core/wire-timestamp';
import { HttpErrorResponse } from '@angular/common/http';
import { Observable, tap } from 'rxjs';
import { TranslocoService } from '@jsverse/transloco';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { ToastService } from '../../shared/toast/toast.service';
import { ReaderApi } from '../reader-api';
import { LabelsApi } from '../labels/labels.api';
import { LabelsStore } from '../labels/labels.store';
import { ReadingCounts } from '../state/reading-counts.service';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { StoryUnreadStore } from '../state/story-unread.store';
import { TrendingUnreadStore } from '../trending/trending-unread.store';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { MarkReadTarget, markReadTarget } from '../query/mark-read-target';
import { isUnreadOnly } from '../query/query';
import { ListContext } from '../state/list-context';
import { EntryRowCache } from '../state/entry-row-cache';
import { injectListOnScreen } from './list-cover';

/** Mark all read and mark above read, on the list on screen (#2329). */
@Injectable()
export class MarkReadActions {
  private readonly api = inject(ReaderApi);
  private readonly labelsApi = inject(LabelsApi);
  private readonly confirm = inject(ConfirmService);
  private readonly preferences = inject(PreferencesService);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly savedSearches = inject(SavedSearchesStore);
  private readonly labels = inject(LabelsStore);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly trendingUnread = inject(TrendingUnreadStore);
  private readonly storyUnread = inject(StoryUnreadStore);
  private readonly list = injectListOnScreen();
  private readonly rows = inject(EntryRowCache);

  readonly canMarkAllRead = computed(() => markReadTarget(this.list().selection()) !== null);

  confirmMarkAllRead(): void {
    const list = this.list();
    const target = markReadTarget(list.selection());
    if (!target) return;
    const question = {
      title: this.i18n.translate('reader.markAllReadConfirm'),
      message: this.i18n.translate('reader.markAllReadConfirmMessage'),
      confirmLabel: this.i18n.translate('reader.markAllReadConfirmAction'),
    };
    this.confirmThenRun(question, () => this.markAllReadNow(list, target));
  }

  confirmMarkAboveRead(ids: number[], hideInUnreadList: () => void): void {
    if (ids.length === 0) return;
    const list = this.list();
    const question = {
      title: this.i18n.translate('reader.markAboveReadConfirm'),
      message: this.i18n.translate('reader.markAboveReadConfirmMessage', { count: ids.length }),
      confirmLabel: this.i18n.translate('reader.markAboveReadConfirmAction'),
    };
    this.confirmThenRun(question, () => this.markAboveReadNow(list, ids, hideInUnreadList));
  }

  private confirmThenRun(question: ConfirmData, run: () => void): void {
    if (!this.preferences.confirmMarkRead()) {
      run();
      return;
    }
    this.confirm.askOrStopAsking(question).subscribe((outcome) => {
      if (outcome === 'cancelled') return;
      if (outcome === 'confirmedChecked') this.stopAsking();
      run();
    });
  }

  private stopAsking(): void {
    this.preferences.setConfirmMarkRead(false);
    this.toast.show({ message: this.i18n.translate('reader.markReadConfirmationOff') });
  }

  /** Never a re-fetch: a reload lets the magazine planner lift newer posts above the boundary. */
  private markAboveReadNow(list: ListContext, ids: number[], hideInUnreadList: () => void): void {
    const hideLocally = isUnreadOnly(list.selection())
      ? hideInUnreadList
      : () => this.rows.markHiddenLocally(ids);
    list.entries.withMutatingCue(this.api.markEntriesRead(ids)).subscribe({
      next: () => {
        this.storyUnread.markEntriesReadConfirmed(ids);
        hideLocally();
        this.recount();
      },
      error: (error: HttpErrorResponse) =>
        list.entries.reportMutationFailure(error, () =>
          this.markAboveReadNow(list, ids, hideInUnreadList),
        ),
    });
  }

  private markAllReadNow(list: ListContext, target: MarkReadTarget): void {
    const until = list.entries.loadedAt() || wireTimestamp(new Date());
    this.readingCounts.markTargetRead(target);
    const request = this.markReadRequest(target, until).pipe(
      tap({
        error: () => {
          this.readingCounts.reload();
          this.labels.reload();
        },
      }),
    );
    list.entries.runThenReload(request, () => {
      this.rows.markHiddenLocally(list.entries.entries().map((entry) => entry.id));
      list.showMarkedAllRead();
      this.recount();
    });
  }

  private recount(): void {
    this.readingCounts.reload();
    this.savedSearches.load();
    this.labels.reload();
    this.followedStories.recountUnread();
    this.trendingUnread.recountUnread();
  }

  private markReadRequest(target: MarkReadTarget, until: string): Observable<void> {
    switch (target.scope) {
      case 'search':
        return this.api.markSearchRead(target.term, until);
      case 'for-you':
        return this.api.markForYouRead(until);
      case 'your-stream':
        return this.api.markYourStreamRead(until);
      case 'saved-searches':
        return this.api.markSavedSearchesRead(until);
      case 'saved-search':
        return this.api.markSingleSavedSearchRead(target.id, until);
      case 'labeled':
        return this.labelsApi.markArticlesRead(target.label, until);
      case 'trending-story':
        return this.api.markTrendingStoryRead(target.id, until);
      default:
        return this.api.markRead(target, until);
    }
  }
}
