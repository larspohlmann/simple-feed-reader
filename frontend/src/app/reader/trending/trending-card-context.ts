import { InjectionToken, Provider, computed, effect, inject, untracked } from '@angular/core';
import { ReaderRouteState } from '../shell/reader-route-state.service';
import { trendingWindowOf } from '../query/query';
import { TrendingBuiltAt } from './trending-built-at';
import { StoryUnreadStore } from '../state/story-unread.store';
import { TrendingUnreadStore } from './trending-unread.store';

/** Each Trending story's unread count, for its card on the reader's list (#3104). */
export interface TrendingCardContext {
  countUnread(storyId: number): number;
}

export const TRENDING_CARD_CONTEXT = new InjectionToken<TrendingCardContext>(
  'TRENDING_CARD_CONTEXT',
);

/** Keeps the unread counts loaded while the Trending list is on screen, again whenever its window is rebuilt. */
export function provideTrendingCardContext(): Provider {
  return {
    provide: TRENDING_CARD_CONTEXT,
    useFactory: (): TrendingCardContext => {
      const store = inject(TrendingUnreadStore);
      const storyUnread = inject(StoryUnreadStore);
      const routeState = inject(ReaderRouteState);
      const builtAt = inject(TrendingBuiltAt);
      const window = computed(() => trendingWindowOf(routeState.selection()));
      const rebuiltAt = computed(() => {
        const shown = window();
        return shown === null ? null : builtAt.at(shown);
      });
      effect(() => {
        const shown = window();
        rebuiltAt();
        untracked(() => (shown === null ? store.leave() : store.load(shown)));
      });
      return { countUnread: (storyId) => storyUnread.countUnread(storyId) };
    },
  };
}
