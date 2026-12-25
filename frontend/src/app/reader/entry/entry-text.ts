import { isLink } from '../../shared/short-link';
import { EntryDto } from '../models';

/** A post: an entry whose title the server derived from its text. */
export function isPost(entry: Pick<EntryDto, 'titleDerived'>): boolean {
  return entry.titleDerived;
}

/** What a card shows in its headline slot: a post's own text, since its derived title only
 *  repeats it — the title when the text came out empty. */
export function entryHeadline(entry: EntryDto): string {
  return isPost(entry) ? entry.excerpt || entry.title : entry.title;
}

/** The dek a card renders: none for a post, whose text is already its headline. */
export function entryDek(entry: EntryDto): string {
  return isPost(entry) ? '' : entry.excerpt;
}

/** What names an entry where some text is required: its title, or who posted it when it has none. */
export function entryDisplayTitle(entry: Pick<EntryDto, 'title' | 'source' | 'poster'>): string {
  return entry.title || (entry.poster?.name ?? entry.source);
}

/** The text without the lines that hold nothing but links, which a link card beside it already shows. */
export function withoutLinkLines(text: string): string {
  return text
    .split('\n')
    .filter((line) => !isLinkLine(line))
    .join('\n');
}

export function withoutLinkLinesBesideCard(
  entry: Pick<EntryDto, 'linkCards'>,
  text: string,
): string {
  return entry.linkCards.length > 0 ? withoutLinkLines(text) : text;
}

function isLinkLine(line: string): boolean {
  const words = line.split(/\s+/).filter((word) => word !== '');
  return words.length > 0 && words.every(isLink);
}
