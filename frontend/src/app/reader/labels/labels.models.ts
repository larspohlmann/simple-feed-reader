/** The longest label name the server stores. */
export const LABEL_NAME_MAX = 60;

/** A label as an entry row carries it. */
export interface LabelPill {
  id: number;
  name: string;
  color: string | null;
  icon: string | null;
}

/** What draws a label: its icon and colour, each null for the plain default. */
export type LabelGlyph = Pick<LabelPill, 'icon' | 'color'>;

/** What an edit sets on a label; it replaces all three. */
export type LabelChange = Omit<LabelPill, 'id'>;

/** A label with how many of the reader's favorites, kept posts and saved articles carry it. */
export interface LabelTally extends LabelPill {
  favoriteCount: number;
  keptCount: number;
  articleCount: number;
}

/** The favorites and kept posts that carry no label. */
export interface UnlabeledTally {
  favoriteCount: number;
  keptCount: number;
}

/** What a favorites or kept list is narrowed to: one label, or the posts without any. */
export type LabelFilter = number | 'unlabeled';

/** The saved collections a label sorts. */
export type LabelCollection = 'favorites' | 'kept';

/** Each collection's sidebar icon, chevron label key, and the tally field counting its posts. */
export const COLLECTIONS: Record<
  LabelCollection,
  { icon: string; toggleKey: string; countField: 'favoriteCount' | 'keptCount' }
> = {
  favorites: {
    icon: 'star',
    toggleKey: 'reader.labels.toggleFavorites',
    countField: 'favoriteCount',
  },
  kept: { icon: 'bookmark', toggleKey: 'reader.labels.toggleKept', countField: 'keptCount' },
};

export interface LabelTalliesResponse {
  labels: LabelTally[];
  unlabeled: UnlabeledTally;
}

export function toLabelPill({ id, name, color, icon }: LabelPill): LabelPill {
  return { id, name, color, icon };
}
