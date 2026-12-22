import { LinkCardDto } from '../../link-card/link-card';
import { EntryDto } from '../../models';
import { entryHeadline, isPost } from '../../entry/entry-text';
import { coverAspectRatio, entryImage, portraitCoverRatio } from '../preview-image';
import { BlockCard } from './magazine-block';

const MIN_WIDTH = 800;
const WIDEST_RATIO = 2;
const LONGEST_HEADLINE = 90;
/** Longer than an entry's: the post's own text is above the picture, not on it. */
const LONGEST_LINK_HEADLINE = 110;

/** Reads no field of `ENTRY_STATE_KEYS`: those arrive after the row, and the card would change shape under the reader. */
export function fillsBackdrop({ entry, story }: BlockCard): boolean {
  return (
    story === null &&
    isPlainArticle(entry) &&
    showsNoOtherEntries(entry) &&
    hasBackdropPicture(entry) &&
    hasBackdropHeadline(entry)
  );
}

/** Whether the shared page's own card can lie on its picture. */
export function suitsLinkCover({ imageUrl, title }: LinkCardDto): boolean {
  return imageUrl !== null && title.length > 0 && title.length <= LONGEST_LINK_HEADLINE;
}

function isPlainArticle(entry: EntryDto): boolean {
  return (
    !isPost(entry) &&
    entry.share === null &&
    entry.canonicalItemId === null &&
    entry.community === null &&
    entry.shortPlayerUrl === null
  );
}

function showsNoOtherEntries(entry: EntryDto): boolean {
  return entry.thread.length === 0 && !entry.foldedShares?.length && !entry.duplicates?.length;
}

function hasBackdropPicture(entry: EntryDto): boolean {
  const width = entryImage(entry)?.width ?? 0;
  const ratio = coverAspectRatio(entry);
  return (
    width >= MIN_WIDTH &&
    ratio !== null &&
    ratio <= WIDEST_RATIO &&
    portraitCoverRatio(entry) === null
  );
}

function hasBackdropHeadline(entry: EntryDto): boolean {
  const { length } = entryHeadline(entry);
  return length > 0 && length <= LONGEST_HEADLINE;
}
