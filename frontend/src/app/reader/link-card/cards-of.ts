import { EntryDto } from '../models';
import { LinkCardDto } from './link-card';

export function cardsOf(entry: EntryDto): LinkCardDto[] {
  return [...entry.linkCards, ...entry.thread.flatMap((reply) => reply.linkCard ?? [])];
}
