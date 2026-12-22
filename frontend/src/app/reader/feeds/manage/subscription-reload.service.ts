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

  afterWrite(changed: readonly ExclusionSurface[]): void {
    this.subscriptions.reloadQuietly();
    if (changed.includes('forYou')) this.forYouCount.load();
    if (changed.includes('yourStream')) this.yourStreamCount.load();
    if (changed.includes('savedSearches')) this.savedSearches.load();
    if (changed.includes('trending')) {
      this.followedStories.load();
      this.trendingCount.load();
    }
    changed.forEach((surface) => this.entries.reloadIfShowing(surface));
  }

  /** For a write that moved For you and Your stream; `afterWrite` has asked for a switched one. */
  loadUnswitchedCounts(switched: readonly ExclusionSurface[]): void {
    if (!switched.includes('forYou')) this.forYouCount.load();
    if (!switched.includes('yourStream')) this.yourStreamCount.load();
  }

  /** A subscribe or unsubscribe moves which favorites and kept posts count, the label tallies' among them. */
  afterMembershipChange(): void {
    this.subscriptions.reloadQuietly();
    this.labels.reload();
    this.followedStories.load();
    this.trendingCount.load();
    this.loadForYouAndYourStream();
  }

  afterPlacementChange(): void {
    this.subscriptions.reloadQuietly();
    this.loadForYouAndYourStream();
  }

  /** Feeds arrived, from an import or a refresh, so the subscriptions are loaded anew. */
  afterImport(): void {
    this.subscriptions.load();
    this.loadForYouAndYourStream();
  }

  private loadForYouAndYourStream(): void {
    this.forYouCount.load();
    this.yourStreamCount.load();
  }
}
