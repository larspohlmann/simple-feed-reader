import { settled } from '../../core/indexed-db';
import { LINK_ARTICLE_OWNERS } from './offline-database';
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

/** One transaction, so no other tab can store an item between reading the items and dropping what it owns. */
export function readIndexesDroppingOrphans(database: IDBDatabase): Promise<StoredIndexes> {
  const indexes: StoredIndexes = { itemIds: new Set(), imageSummaries: new Map() };
  try {
    const tx = database.transaction(
      ['items', 'imageSummaries', 'images', 'linkArticles'],
      'readwrite',
    );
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
    dropUnownedLinkArticles(tx.objectStore('linkArticles'), indexes);
    return settled(tx, () => indexes, indexes);
  } catch {
    return Promise.resolve(indexes);
  }
}

/** Walks the owner index's keys, so the sweep never reads an article's content. */
function dropUnownedLinkArticles(linkArticles: IDBObjectStore, indexes: StoredIndexes): void {
  const owned = new Set<IDBValidKey>();
  linkArticles.index(LINK_ARTICLE_OWNERS).openKeyCursor().onsuccess = (event) => {
    const cursor = (event.target as IDBRequest<IDBCursor | null>).result;
    if (cursor) {
      if (indexes.itemIds.has(cursor.key as number)) owned.add(cursor.primaryKey);
      cursor.continue();
      return;
    }
    const urls = linkArticles.getAllKeys();
    urls.onsuccess = () => {
      for (const url of urls.result) if (!owned.has(url)) linkArticles.delete(url);
    };
  };
}
