import { Injectable, inject } from '@angular/core';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { SavedSearchesStore } from '../../state/saved-searches.store';
import { EntriesStore } from '../../state/entries.store';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { TrendingCountStore } from '../../trending/trending-count.store';
import { ExclusionSurface } from '../../feed-exclusions';
import { LabelsStore } from '../../labels/labels.store';
import { ForYouCountStore } from '../../state/for-you-count.store';
import { YourStreamCountStore } from '../../state/your-stream-count.store';

/** Reloads what a subscription write changed. */
@Injectable({ providedIn: 'root' })
export class SubscriptionReload {
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly savedSearches = inject(SavedSearchesStore);
  private readonly entries = inject(EntriesStore);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly trendingCount = inject(TrendingCountStore);
  private readonly labels = inject(LabelsStore);
  private readonly forYouCount = inject(ForYouCountStore);
  private readonly yourStreamCount = inject(YourStreamCountStore);

  /** All items has none of its own: the subscription reload carries its counts. */
  private readonly surfaceCountReloads: Readonly<Record<ExclusionSurface, () => void>> = {
    allItems: () => undefined,
    forYou: () => this.forYouCount.load(),
    yourStream: () => this.yourStreamCount.load(),
    savedSearches: () => this.savedSearches.load(),
    trending: () => {
      this.followedStories.load();
      this.trendingCount.load();
    },
  };

  afterWrite(changed: readonly ExclusionSurface[]): void {
    this.subscriptions.reloadQuietly();
    changed.forEach((surface) => {
      this.reloadSurfaceCounts(surface);
      this.entries.reloadIfShowing(surface);
    });
  }

  reloadSurfaceCounts(surface: ExclusionSurface): void {
    this.surfaceCountReloads[surface]();
  }

  /** A subscribe or unsubscribe moves which favorites and kept posts count, the label tallies' among them. */
  afterMembershipChange(): void {
    this.afterPlacementChange();
    this.labels.reload();
    this.followedStories.load();
    this.trendingCount.load();
  }

  afterPlacementChange(): void {
    this.subscriptions.reloadQuietly();
    this.loadForYouAndYourStream();
  }

  /** Feeds came or went with an import, a refresh or a social account, so the subscriptions are loaded anew. */
  afterImport(): void {
    this.subscriptions.load();
    this.loadForYouAndYourStream();
  }

  loadForYouAndYourStream(): void {
    this.forYouCount.load();
    this.yourStreamCount.load();
  }
}
