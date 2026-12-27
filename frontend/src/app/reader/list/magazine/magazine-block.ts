import { EntryDto } from '../../models';
import { TrendingStoryDto } from '../../trending/trending.models';

/** What a single-entry block carries: the entry it lays out, and the story that entry leads (#2328). */
export interface BlockCard {
  entry: EntryDto;
  story: TrendingStoryDto | null;
}

/** The kinds a template authors, and the only ones the demotion ladder walks. */
const TEMPLATE_KINDS = ['hero', 'wide', 'quote', 'split', 'kicker', 'thumb', 'compact'] as const;

/** The blocks a share claims whatever slot it was given (#1502, #1522, #1612, #1668). */
export const SHARE_KINDS = ['thread', 'link', 'media', 'quoting'] as const;

/** Every block kind that can carry a single entry. */
export const ENTRY_KINDS = [...TEMPLATE_KINDS, 'backdrop', 'linkCover', ...SHARE_KINDS] as const;

export type TemplateKind = (typeof TEMPLATE_KINDS)[number];
export type ShareKind = (typeof SHARE_KINDS)[number];
export type EntryKind = (typeof ENTRY_KINDS)[number];

export type MagazineBlock =
  | ({ kind: Exclude<EntryKind, 'split'> } & BlockCard)
  | ({ kind: 'split'; imageSide: 'left' | 'right' } & BlockCard)
  | {
      kind: 'group';
      subscriptionId: number;
      source: string;
      /** The run's whole owned tail — the widget previews some and expands the rest. */
      entries: EntryDto[];
      /** How many rows the widget shows before "Show more". */
      previewCount: number;
    };

/** The block's one entry, or null for a group, which carries several: no recommendation strip, no undo offer, and it
 *  never leaves as a unit. */
export function singleEntry(block: MagazineBlock): EntryDto | null {
  return block.kind === 'group' ? null : block.entry;
}

/** Measured at 390px viewport width. The planner's budget is in these units;
 *  they need only be right relative to each other. A quote share's and a
 *  thread's height is their entry's (`quotingHeight`, `threadHeight`). */
export const BLOCK_HEIGHT: Record<Exclude<EntryKind, 'quoting' | 'thread'>, number> = {
  hero: 463,
  backdrop: 457,
  linkCover: 585,
  link: 463,
  media: 463,
  wide: 321,
  quote: 180,
  split: 150,
  kicker: 140,
  thumb: 90,
  compact: 66,
};

/** Where a slot goes when its entry cannot fill it. Applied REPEATEDLY until
 *  the slot fits or reaches `compact` — one step is not enough: demoting a hero
 *  to `wide` in an image-less view still leaves an image block with no image. */
export const DEMOTION: Record<TemplateKind, TemplateKind> = {
  hero: 'wide',
  wide: 'split',
  split: 'thumb',
  thumb: 'compact',
  quote: 'kicker',
  kicker: 'compact',
  compact: 'compact',
};
