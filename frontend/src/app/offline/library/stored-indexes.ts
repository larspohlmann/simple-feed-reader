import { settled } from '../../core/indexed-db';
import { OfflineImageSummary } from './offline-records';

/** Null once the entry was the image's last owner. */
export function dropOwner<T extends { entryIds: number[] }>(owned: T, entryId: number): T | null {
  const entryIds = owned.entryIds.filter((ownerId) => ownerId !== entryId);
  return entryIds.length === 0 ? null : { ...owned, entryIds };
}

export interface StoredIndexes {
  itemIds: Set<number>;
  imageSummaries: Map<string, OfflineImageSummary>;
}

/** One transaction, so no other tab can store an item between reading the items and dropping its images. */
export function readIndexesDroppingOrphans(database: IDBDatabase): Promise<StoredIndexes> {
  const indexes: StoredIndexes = { itemIds: new Set(), imageSummaries: new Map() };
  try {
    const tx = database.transaction(['items', 'imageSummaries', 'images'], 'readwrite');
    const keys = tx.objectStore('items').getAllKeys() as IDBRequest<number[]>;
    keys.onsuccess = () => (indexes.itemIds = new Set(keys.result));
    const images = tx.objectStore('images');
    tx.objectStore('imageSummaries').openCursor().onsuccess = (event) => {
      const cursor = (event.target as IDBRequest<IDBCursorWithValue | null>).result;
      if (!cursor) return;
      const summary = cursor.value as OfflineImageSummary;
      if (summary.entryIds.some((entryId) => indexes.itemIds.has(entryId))) {
        indexes.imageSummaries.set(summary.url, summary);
      } else {
        cursor.delete();
        images.delete(summary.url);
      }
      cursor.continue();
    };
    return settled(tx, () => indexes, indexes);
  } catch {
    return Promise.resolve(indexes);
  }
}
