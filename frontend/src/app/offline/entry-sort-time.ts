import { EntryDto } from '../reader/models';

/** The server's Kept order key: the publish time, but never later than the fetch time. */
export function entrySortTime(entry: Pick<EntryDto, 'publishedAt' | 'createdAt'>): number {
  const fetchedAt = Date.parse(entry.createdAt);
  return Math.min(Date.parse(entry.publishedAt ?? entry.createdAt), fetchedAt);
}
