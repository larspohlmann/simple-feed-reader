import { OfflineImage, OfflineImageSummary } from './offline-records';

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
  return new Promise((resolve) => {
    const indexes: StoredIndexes = { itemIds: new Set(), imageSummaries: new Map() };
    try {
      const tx = database.transaction(['items', 'images'], 'readwrite');
      const keys = tx.objectStore('items').getAllKeys() as IDBRequest<number[]>;
      keys.onsuccess = () => (indexes.itemIds = new Set(keys.result));
      tx.objectStore('images').openCursor().onsuccess = (event) => {
        const cursor = (event.target as IDBRequest<IDBCursorWithValue | null>).result;
        if (!cursor) return;
        const image = cursor.value as OfflineImage;
        if (image.entryIds.some((entryId) => indexes.itemIds.has(entryId))) {
          indexes.imageSummaries.set(image.url, { size: image.size, entryIds: image.entryIds });
        } else {
          cursor.delete();
        }
        cursor.continue();
      };
      tx.oncomplete = () => resolve(indexes);
      tx.onerror = () => resolve(indexes);
      tx.onabort = () => resolve(indexes);
    } catch {
      resolve(indexes);
    }
  });
}
