import { InjectionToken, Provider, effect, inject, untracked } from '@angular/core';
import { ReaderRouteState } from '../shell/reader-route-state.service';
import { trendingWindowOf } from '../query/query';
import { TrendingBuiltAt } from './trending-built-at';
import { TrendingUnreadStore } from './trending-unread.store';

/** A Trending card's unread count, where the reader shell keeps one (#3104). */
export interface StoryUnread {
  countUnread(storyId: number): number;
}

export const STORY_UNREAD = new InjectionToken<StoryUnread>('STORY_UNREAD');

/** Loads the counts for the Trending window on screen, again whenever that window is rebuilt. */
export function provideStoryUnread(): Provider {
  return {
    provide: STORY_UNREAD,
    useFactory: (): StoryUnread => {
      const store = inject(TrendingUnreadStore);
      const routeState = inject(ReaderRouteState);
      const builtAt = inject(TrendingBuiltAt);
      effect(() => {
        const window = trendingWindowOf(routeState.selection());
        if (window === null) return;
        builtAt.at(window);
        untracked(() => store.load(window));
      });
      return store;
    },
  };
}
