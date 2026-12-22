import { fillsBackdrop } from './magazine-backdrop';
import { BlockCard, EntryKind, MagazineBlock, SHARE_KINDS } from './magazine-block';
import { blockHeight } from './magazine-block-height';
import { FEATURED_PAGE_HEIGHT_CAP, seed } from './magazine-page';
import { fits } from './magazine-slot-fit';

const PICTURE_KINDS = ['backdrop', 'linkCover'] as const;
const FEATURE_KINDS = ['hero', ...PICTURE_KINDS] as const;
const TALL_KINDS: readonly MagazineBlock['kind'][] = [...FEATURE_KINDS, ...SHARE_KINDS];

/** Blocks from one card of `kinds` to the next; the seed adds one on some pages. */
interface Spacing {
  readonly kinds: readonly MagazineBlock['kind'][];
  readonly every: number;
  readonly salt: number;
}

const PICTURE_SPACING: Spacing = { kinds: PICTURE_KINDS, every: 4, salt: 307 };
const LARGE_CARD_SPACING: Spacing = { kinds: FEATURE_KINDS, every: 3, salt: 401 };
const POSITION_SALT = 419;

export interface FeaturePage {
  readonly page: number;
  readonly kinds: readonly EntryKind[];
  readonly cards: readonly BlockCard[];
  readonly before: readonly MagazineBlock[];
}

interface Feature {
  readonly kind: (typeof FEATURE_KINDS)[number];
  readonly position: number;
}

/** A link takes a cover whatever its card holds: that arrives after the row, and a plan that read it would
 *  reshuffle. A card that does not suit one stays plain (`suitsLinkCover`). */
const FILLS: Record<Feature['kind'], (card: BlockCard) => boolean> = {
  hero: ({ entry }) => fits('hero', entry),
  backdrop: fillsBackdrop,
  linkCover: ({ story }) => story === null,
};

/** Templates alone leave a mixed list almost without large cards: their hero slot rarely meets a large
 *  picture. So a page may give one of its entries a large card once none came for a while. */
export function withFeature(page: FeaturePage): EntryKind[] {
  return place(page, findFeature(page));
}

/** For a page meant to stay text: only the links it already shows may take a large card. */
export function withLinkCover(page: FeaturePage): EntryKind[] {
  return place(page, isDue(page, PICTURE_SPACING) ? pickOne(page, ['linkCover']) : null);
}

function place({ kinds }: FeaturePage, feature: Feature | null): EntryKind[] {
  return kinds.map((kind, position) => (feature?.position === position ? feature.kind : kind));
}

function findFeature(page: FeaturePage): Feature | null {
  const pictureDue = isDue(page, PICTURE_SPACING);
  const heroSlot = page.kinds.indexOf('hero');
  if (heroSlot !== -1) {
    const isPromoted = pictureDue && fillsBackdrop(page.cards[heroSlot]);
    return isPromoted ? { kind: 'backdrop', position: heroSlot } : null;
  }

  const picture = pictureDue ? pickOne(page, PICTURE_KINDS) : null;
  if (picture) return picture;
  return isDue(page, LARGE_CARD_SPACING) ? pickOne(page, ['hero']) : null;
}

function isDue({ page, before }: FeaturePage, { kinds, every, salt }: Spacing): boolean {
  const distance = every + Math.round(seed(page, salt));
  return !before.slice(1 - distance).some(({ kind }) => kinds.includes(kind));
}

function pickOne(page: FeaturePage, kinds: readonly Feature['kind'][]): Feature | null {
  const candidates = page.cards
    .flatMap((_card, position) => kinds.map((kind) => ({ kind, position })))
    .filter((feature) => canTake(page, feature));
  const pick = Math.floor(seed(page.page, POSITION_SALT) * candidates.length);
  return candidates.at(pick) ?? null;
}

function canTake(page: FeaturePage, feature: Feature): boolean {
  const { kind, position } = feature;
  const current = page.kinds[position];
  if (!FILLS[kind](page.cards[position])) return false;
  // The link is on the page already, a little lower than its cover, so the height cap does not hold it back.
  if (kind === 'linkCover')
    return current === 'link' && standsClearOf(page, position, FEATURE_KINDS);
  return (
    !TALL_KINDS.includes(current) &&
    standsClearOf(page, position, TALL_KINDS) &&
    hasRoomFor(page, feature)
  );
}

/** The last slot stays closed: the next page may open on a tall card. */
function standsClearOf(
  page: FeaturePage,
  position: number,
  crowding: readonly MagazineBlock['kind'][],
): boolean {
  const isLast = position === page.kinds.length - 1;
  return !isLast && !neighboursOf(page, position).some((kind) => crowding.includes(kind));
}

function hasRoomFor({ kinds, cards }: FeaturePage, feature: Feature): boolean {
  const height = cards.reduce((sum, { entry, story }, position) => {
    const kind = position === feature.position ? feature.kind : kinds[position];
    return sum + blockHeight(kind, entry, story);
  }, 0);
  return height <= FEATURED_PAGE_HEIGHT_CAP;
}

function neighboursOf({ kinds, before }: FeaturePage, position: number): MagazineBlock['kind'][] {
  const previous = position === 0 ? before.at(-1)?.kind : kinds[position - 1];
  return [previous, kinds[position + 1]].filter((kind) => kind !== undefined);
}
