import { fillsBackdrop } from './magazine-backdrop';
import { BlockCard, EntryKind, MagazineBlock, SHARE_KINDS } from './magazine-block';
import { blockHeight } from './magazine-block-height';
import { FEATURED_PAGE_HEIGHT_CAP, seed } from './magazine-page';
import { fits } from './magazine-slot-fit';

const FEATURE_KINDS = ['hero', 'backdrop'] as const;
const TALL_KINDS: readonly MagazineBlock['kind'][] = [...FEATURE_KINDS, ...SHARE_KINDS];

/** Blocks from one card of `kinds` to the next; the seed adds one on some pages. */
interface Spacing {
  readonly kinds: readonly MagazineBlock['kind'][];
  readonly every: number;
  readonly salt: number;
}

const BACKDROP_SPACING: Spacing = { kinds: ['backdrop'], every: 6, salt: 307 };
const LARGE_CARD_SPACING: Spacing = { kinds: FEATURE_KINDS, every: 4, salt: 401 };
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

/** Templates alone leave a mixed list almost without large cards: their hero slot rarely meets a large
 *  picture. So a page may give one of its entries a large card once none came for a while. */
export function withFeature(page: FeaturePage): EntryKind[] {
  const feature = findFeature(page);
  return page.kinds.map((kind, position) => (feature?.position === position ? feature.kind : kind));
}

function findFeature(page: FeaturePage): Feature | null {
  const backdropDue = isDue(page, BACKDROP_SPACING);
  const heroSlot = page.kinds.indexOf('hero');
  if (heroSlot !== -1) {
    const isPromoted = backdropDue && fillsBackdrop(page.cards[heroSlot]);
    return isPromoted ? { kind: 'backdrop', position: heroSlot } : null;
  }

  const backdrop = backdropDue ? pickFeature(page, 'backdrop', fillsBackdrop) : null;
  if (backdrop) return backdrop;
  if (!isDue(page, LARGE_CARD_SPACING)) return null;
  return pickFeature(page, 'hero', ({ entry }) => fits('hero', entry));
}

function isDue({ page, before }: FeaturePage, { kinds, every, salt }: Spacing): boolean {
  const distance = every + Math.round(seed(page, salt));
  return !before.slice(1 - distance).some(({ kind }) => kinds.includes(kind));
}

function pickFeature(
  page: FeaturePage,
  kind: Feature['kind'],
  isFilledBy: (card: BlockCard) => boolean,
): Feature | null {
  const positions = page.cards.flatMap((card, position) =>
    isOpen(page, position) && isFilledBy(card) && hasRoomFor(page, { kind, position })
      ? [position]
      : [],
  );
  if (positions.length === 0) return null;
  const pick = Math.floor(seed(page.page, POSITION_SALT) * positions.length);
  return { kind, position: positions[pick] };
}

function hasRoomFor({ kinds, cards }: FeaturePage, feature: Feature): boolean {
  const height = cards.reduce((sum, { entry, story }, position) => {
    const kind = position === feature.position ? feature.kind : kinds[position];
    return sum + blockHeight(kind, entry, story);
  }, 0);
  return height <= FEATURED_PAGE_HEIGHT_CAP;
}

/** The last slot stays closed: the next page may open on a tall card. */
function isOpen({ kinds, before }: FeaturePage, position: number): boolean {
  const previous = position === 0 ? before.at(-1)?.kind : kinds[position - 1];
  return (
    position < kinds.length - 1 &&
    !isTall(kinds[position]) &&
    !isTall(kinds[position + 1]) &&
    !isTall(previous)
  );
}

function isTall(kind: MagazineBlock['kind'] | undefined): boolean {
  return kind !== undefined && TALL_KINDS.includes(kind);
}
