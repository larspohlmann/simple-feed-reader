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

/** A label with how many of the reader's favorites, kept posts, articles in all and unread articles carry it, and how
 *  many rules set it. */
export interface LabelTally extends LabelPill {
  favoriteCount: number;
  keptCount: number;
  articleCount: number;
  unreadCount: number;
  ruleCount: number;
  positions: LabelPositions;
}

/** A label's place in each collection's own order. */
export type LabelPositions = Record<LabelCollection, number>;

/** The favorites and kept posts that carry no label. */
export interface UnlabeledTally {
  favoriteCount: number;
  keptCount: number;
}

/** What narrows a list: one label, or, in favorites and kept only, the posts without any. */
export type LabelFilter = number | 'unlabeled';

/** The lists a label narrows: the saved collections, and every labelled article. */
export type LabelCollection = 'favorites' | 'kept' | 'labeled';

/** Each collection's sidebar icon, chevron label key, and the tally field its label rows show. */
export const COLLECTIONS = {
  favorites: {
    icon: 'star',
    toggleKey: 'reader.labels.toggleFavorites',
    countField: 'favoriteCount',
  },
  kept: { icon: 'bookmark', toggleKey: 'reader.labels.toggleKept', countField: 'keptCount' },
  labeled: { icon: 'label', toggleKey: 'reader.labels.toggleLabeled', countField: 'unreadCount' },
} as const satisfies Record<
  LabelCollection,
  { icon: string; toggleKey: string; countField: 'favoriteCount' | 'keptCount' | 'unreadCount' }
>;

export function isLabelCollection(kind: string): kind is LabelCollection {
  return Object.hasOwn(COLLECTIONS, kind);
}

export interface LabelTalliesResponse {
  labels: LabelTally[];
  unlabeled: UnlabeledTally;
  /** Every article that carries a label, once however many it has. */
  labeledCount: number;
  /** The unread ones among them. */
  unreadLabeledCount: number;
}

export function toLabelPill({ id, name, color, icon }: LabelPill): LabelPill {
  return { id, name, color, icon };
}
