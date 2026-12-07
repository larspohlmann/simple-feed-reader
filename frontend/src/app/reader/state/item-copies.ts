import { Signal } from '@angular/core';
import { EntryDto } from '../models';

type Records = ReadonlyMap<number, Signal<EntryDto>>;

/** The other cached entries of `entry`'s item, every feed copy of one social post (#2404); none for an article. */
export function findCopies(records: Records, entry: EntryDto): EntryDto[] {
  if (entry.canonicalItemId === null) return [];
  return [...records.values()]
    .map((record) => record())
    .filter((row) => row.id !== entry.id && row.canonicalItemId === entry.canonicalItemId);
}

export function collectCopyIds(records: Records, entry: EntryDto): number[] {
  return [entry.id, ...findCopies(records, entry).map((copy) => copy.id)];
}

export function collectIdsWithCopies(records: Records, ids: Iterable<number>): number[] {
  const distinct = [...new Set(ids)];
  const itemIds = distinct.map((id) => records.get(id)?.().canonicalItemId ?? null);
  if (itemIds.every((itemId) => itemId === null)) return distinct;
  const idsByItem = groupIdsByItem(records);
  return distinct.flatMap((id, index) => {
    const itemId = itemIds[index];
    return (itemId === null ? undefined : idsByItem.get(itemId)) ?? [id];
  });
}

function groupIdsByItem(records: Records): Map<number, number[]> {
  const idsByItem = new Map<number, number[]>();
  for (const [id, record] of records) {
    const itemId = record().canonicalItemId;
    if (itemId === null) continue;
    idsByItem.set(itemId, [...(idsByItem.get(itemId) ?? []), id]);
  }
  return idsByItem;
}
