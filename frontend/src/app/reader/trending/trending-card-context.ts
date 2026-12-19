import {
  InjectionToken,
  Provider,
  Signal,
  computed,
  effect,
  inject,
  untracked,
} from '@angular/core';
import { ReaderRouteState } from '../shell/reader-route-state.service';
import { trendingWindowOf } from '../query/query';
import { TrendingBuiltAt } from './trending-built-at';
import { TrendingWindow } from './trending.models';
import { TrendingUnreadStore } from './trending-unread.store';

/** What a Trending card on the reader's list knows of that list (#3104): the window its counts cover, null off the
 *  Trending list, and each story's unread count. */
export interface TrendingCardContext {
  readonly window: Signal<TrendingWindow | null>;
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
      return { window, countUnread: (storyId) => store.countUnread(storyId) };
    },
  };
}
