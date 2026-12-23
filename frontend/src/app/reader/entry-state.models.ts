import type { EntryDto } from './models';

/** The per-user fields a list row leaves to `POST /api/entries/state` (#2779). */
export const ENTRY_STATE_KEYS = [
  'isFavorite',
  'isKept',
  'keptAt',
  'isLiked',
  'isShared',
  'savedSearches',
  'story',
  'labels',
  'social',
  'myVote',
  'isOwnLemmyPost',
  'score',
  'likeCount',
  'commentCount',
] as const;

export type EntryStateKey = (typeof ENTRY_STATE_KEYS)[number];

/** One row of `POST /api/entries/state`. */
export type EntryStateDto = Pick<EntryDto, EntryStateKey> & { id: number };

/** A row as a list sends it: no per-user state, which the state call fills in. */
export type EntryListRowDto = Omit<EntryDto, EntryStateKey | 'stateLoaded'>;

/** What `PATCH /api/entries/{id}/state` answers. */
export interface SavedEntryStateDto {
  entryId: number;
  isHidden: boolean;
  isFavorite: boolean;
  isKept: boolean;
  isShared: boolean;
  sharedAt: string | null;
  hiddenAt: string | null;
  isViewed: boolean;
  viewedAt: string | null;
  isDeleted: boolean;
}
