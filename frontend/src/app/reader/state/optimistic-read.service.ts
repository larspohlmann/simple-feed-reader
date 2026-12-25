import { Injectable, inject } from '@angular/core';
import { LabelsStore, UnreadMove } from '../labels/labels.store';
import { EntryDto } from '../models';
import { TrendingUnreadStore } from '../trending/trending-unread.store';
import { StateSaveOutcome } from './entries.store';
import { EntryRowCache } from './entry-row-cache';
import { FollowedStoriesStore } from './followed-stories.store';
import { ReadingCounts } from './reading-counts.service';
import { SavedSearchesStore } from './saved-searches.store';
import { StoryUnreadStore } from './story-unread.store';
import { SubscriptionsStore } from './subscriptions.store';

/** Reads a post in every unread count it is part of, ahead of the server, and knows which counts a read moves. */
@Injectable({ providedIn: 'root' })
export class OptimisticRead {
  private readonly rows = inject(EntryRowCache);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly savedSearches = inject(SavedSearchesStore);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly trendingUnread = inject(TrendingUnreadStore);
  private readonly storyUnread = inject(StoryUnreadStore);
  private readonly labels = inject(LabelsStore);

  /** Lowers the counts of an unread entry each time its read goes out, recounts once it is saved, and puts them back
   *  if it fails. */
  lowerCounts(entry: EntryDto): StateSaveOutcome {
    let labelMove: UnreadMove | null = null;
    return {
      onStarted: () => {
        this.subscriptions.markArticleRead(entry);
        this.savedSearches.markEntryRead(entry.id);
        this.storyUnread.markEntriesRead([entry.id]);
        const shown = this.rows.entry(entry.id) ?? entry;
        labelMove = this.labels.moveUnread(shown, { ...shown, isHidden: true });
      },
      onSaved: () => {
        this.storyUnread.confirmEntriesRead([entry.id]);
        if (mayReadOtherLabels(entry)) this.labels.reload();
        labelMove?.onSaved();
        this.labels.reloadIfStale();
        this.recount();
      },
      onFailed: () => {
        this.subscriptions.markArticleUnread(entry);
        this.savedSearches.markEntryUnread(entry.id);
        this.storyUnread.markEntryUnread(entry.id);
        labelMove?.onFailed();
      },
    };
  }

  /** For posts the server has just marked read; `ids` names them where the caller knows which. */
  recountAfterRead(ids: readonly number[] = []): void {
    this.storyUnread.markEntriesReadConfirmed(ids);
    this.labels.reload();
    this.recount();
  }

  /** For the posts folded under a read row, which the server has just marked read. */
  recountAfterFolded(shares: readonly EntryDto[]): void {
    this.storyUnread.markEntriesReadConfirmed(shares.map((share) => share.id));
    if (shares.some((share) => !share.stateLoaded || share.labels.length > 0)) this.labels.reload();
    else this.labels.reloadIfStale();
    this.recount();
  }

  /** Every count a read moves but the labels', which each caller asks for as its read needs. */
  private recount(): void {
    this.readingCounts.reload();
    this.followedStories.recountUnread();
    this.trendingUnread.recountUnread();
  }
}

/** Whether reading the entry may lower a label its row does not show: a folded copy's, or one still loading. */
function mayReadOtherLabels(entry: EntryDto): boolean {
  if (!entry.stateLoaded) return true;
  const shownIds = new Set(entry.labels.map((label) => label.id));
  return (entry.duplicates ?? []).some(
    (copy) => !copy.stateLoaded || copy.labels.some((label) => !shownIds.has(label.id)),
  );
}
