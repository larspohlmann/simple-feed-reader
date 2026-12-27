import { publishedOrCreated } from '../reader/format';
import { EntryDto } from '../reader/models';

/** Near the server's effective date, which also knows the feed's previous fetch: the publish time, never later than the fetch. */
export function entryEffectiveTime(entry: Pick<EntryDto, 'publishedAt' | 'createdAt'>): number {
  const fetchedAt = Date.parse(entry.createdAt);
  return Math.min(Date.parse(publishedOrCreated(entry)), fetchedAt);
}

/** The Kept order key: the kept time, or the effective date for an item stored without one. */
export function entryKeptTime(
  entry: Pick<EntryDto, 'keptAt' | 'publishedAt' | 'createdAt'>,
): number {
  return entry.keptAt ? Date.parse(entry.keptAt) : entryEffectiveTime(entry);
}
