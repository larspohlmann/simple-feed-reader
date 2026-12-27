import { Params } from '@angular/router';
import { EntryDto } from '../models';
import { entriesOf } from '../state/list-item';
import { StoryCard, TrendingStoryDto } from './trending.models';

/** The glyph that marks a Trending story wherever a card names one. */
export const STORY_ICON = 'trending_up';

/** The glyph a rising story wears in place of it (#3279). */
export const RISING_ICON = 'local_fire_department';

export function storyTitleId(storyId: number): string {
  return `story-title-${storyId}`;
}

export function storyRisingId(storyId: number): string {
  return `story-rising-${storyId}`;
}

export function storySynopsisId(storyId: number): string {
  return `story-synopsis-${storyId}`;
}

/** The router link to a story's list, followed or not (#2128, #2329). */
export function storyListLink(storyId: number): [string, number] {
  return ['/trending/stories', storyId];
}

/** Merged into the current query, so a story opens over the current list but closes an open article (#2479). */
export const STORY_LIST_QUERY_PARAMS = { entry: null, link: null } as const;

/** The same from a list whose path names a saved search: the story's path replaces that one, so the query names it. */
export function buildStoryListQueryParams(savedSearch: string | null): Params {
  return savedSearch === null
    ? STORY_LIST_QUERY_PARAMS
    : { ...STORY_LIST_QUERY_PARAMS, savedSearch };
}

/** The navigation state of a story the sidebar opens as the root, as a feed is: no way back to the list beneath (#2518). */
export function storyRootState(storyId: number): { readonly rootStory: number } {
  return { rootStory: storyId };
}

export function parseRootStory(state: unknown): number | null {
  return typeof state === 'object' &&
    state !== null &&
    'rootStory' in state &&
    typeof state.rootStory === 'number'
    ? state.rootStory
    : null;
}

/** A Trending story is viewed once any of its entries was opened: by the server's word, which counts
 *  entries the card does not show, or because one of its articles or posts was opened here (#2017). */
export function isStoryViewed(story: TrendingStoryDto): boolean {
  return story.viewed || entriesOf(story).some((entry) => entry.isViewed);
}

/** The new sources that make a story rising; null when it is not (#3287). */
export function risingSourcesOf(story: StoryCard): number | null {
  return story.rising ? story.newSourceCount : null;
}

/** Whether a card shows the unread dot: an ordinary row by its read state, a Trending lead by its story. */
export function showsUnreadMark(entry: EntryDto, story: TrendingStoryDto | null): boolean {
  return story ? !isStoryViewed(story) : !entry.isHidden;
}
