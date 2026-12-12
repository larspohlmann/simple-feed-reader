import { LinkCardDto } from '../../reader/link-card/link-card';
import { cardsOf } from '../../reader/link-card/cards-of';
import { EntryDto } from '../../reader/models';

const READABLE_URL = /^https?:\/\//i;

export function linkedCards(entry: EntryDto): LinkCardDto[] {
  const byUrl = new Map<string, LinkCardDto>();
  for (const card of cardsOf(entry)) {
    if (READABLE_URL.test(card.url) && card.readerToken !== '' && !byUrl.has(card.url)) {
      byUrl.set(card.url, card);
    }
  }
  return [...byUrl.values()];
}
