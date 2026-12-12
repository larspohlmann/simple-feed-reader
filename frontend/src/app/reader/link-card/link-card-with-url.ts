import { EntryDto } from '../models';
import { cardsOf } from './cards-of';
import { LinkCardDto } from './link-card';

export function linkCardWithUrl(entries: readonly EntryDto[], url: string): LinkCardDto | null {
  for (const entry of entries) {
    const card = cardsOf(entry).find((candidate) => candidate.url === url);
    if (card) return card;
  }
  return null;
}
