import { Signal, computed, inject } from '@angular/core';
import { LayoutService } from '../layout.service';
import { ReaderRouteState } from './reader-route-state.service';
import { StoryOverlay } from './story-overlay.service';

/** Whether a rightward swipe on the list goes back to the article its search started from,
 *  as the arrow in the list's header does, instead of opening the drawer (#3212). */
export function injectSwipeReturnsToArticle(): Signal<boolean> {
  const screen = inject(LayoutService);
  const routeState = inject(ReaderRouteState);
  const storyOverlay = inject(StoryOverlay);
  return computed(
    () => !screen.isWide() && routeState.searchedFromArticle() && !storyOverlay.open(),
  );
}
