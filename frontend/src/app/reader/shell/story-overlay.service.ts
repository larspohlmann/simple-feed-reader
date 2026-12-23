import { Injectable, computed, inject, signal } from '@angular/core';
import { Location } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NavigationBehaviorOptions, NavigationEnd, Router } from '@angular/router';
import { filter } from 'rxjs';
import { ListPreferences } from '../list/list-preferences.service';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { SelectionOf, sameSelection, trendingStorySelection } from '../query/query';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { TrendingCountStore } from '../trending/trending-count.store';
import { parseRootStory } from '../trending/story';
import { ReaderRouteState } from './reader-route-state.service';

/** A Trending story's list open over the list the reader was on, as an article is (#2329). The list underneath
 *  keeps its rows and its place; closing drops the story's path and keeps that list's URL. */
@Injectable()
export class StoryOverlay {
  private readonly router = inject(Router);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly trendingCount = inject(TrendingCountStore);
  private readonly listPreferences = inject(ListPreferences);
  private readonly location = inject(Location);
  private readonly queryParameters = injectQueryParameters();

  readonly storyId = inject(ReaderRouteState).storyId;
  readonly open = computed(() => this.storyId() !== null);
  private readonly rootStoryId = signal(parseRootStory(this.location.getState()));
  /** A story the sidebar opened is the root (#2518): no back arrow, and the swipe opens the drawer. */
  readonly returnsToList = computed(() => this.open() && this.storyId() !== this.rootStoryId());
  readonly selection = computed(
    (): SelectionOf<'trending-story'> | null => {
      const id = this.storyId();
      if (id === null) return null;
      const applied = this.listPreferences.appliedTo(trendingStorySelection(id));
      return applied.kind === 'trending-story' ? applied : null;
    },
    { equal: (left, right) => (left && right ? sameSelection(left, right) : left === right) },
  );

  constructor() {
    this.router.events
      .pipe(
        filter((event) => event instanceof NavigationEnd),
        takeUntilDestroyed(),
      )
      .subscribe(() => this.rootStoryId.set(this.rootStoryAfterNavigation()));
  }

  close(): void {
    this.returnToListBeneath();
  }

  /** The story is gone from the server: the list beneath takes its place, and the sidebar drops it. */
  leaveStoryThatIsGone(): void {
    this.followedStories.load();
    this.trendingCount.load();
    this.returnToListBeneath({ replaceUrl: true });
  }

  private returnToListBeneath(history: NavigationBehaviorOptions = {}): void {
    const savedSearch = this.queryParameters().get('savedSearch');
    if (savedSearch === null) {
      void this.router.navigate(['/'], { ...history, queryParamsHandling: 'preserve' });
      return;
    }
    void this.router.navigate(['/searches/saved', savedSearch], {
      ...history,
      queryParams: { savedSearch: null },
      queryParamsHandling: 'merge',
    });
  }

  /** Opening or closing one of the root story's articles navigates without the sidebar's mark. */
  private rootStoryAfterNavigation(): number | null {
    const root = this.rootStoryId();
    return parseRootStory(this.location.getState()) ?? (root === this.storyId() ? root : null);
  }
}
