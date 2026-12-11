import { Injectable, Signal, signal } from '@angular/core';
import {
  OfflineArticle,
  OfflineBody,
  OfflineImage,
  OfflineImageSummary,
  OfflineItem,
  OfflineStats,
} from './offline-records';

type StoreName = 'meta' | 'items' | 'bodies' | 'articles' | 'images';

interface OwnerRecord {
  key: 'owner';
  userId: number;
}

interface RequestPlan<T> {
  name: StoreName;
  mode: IDBTransactionMode;
  action: (store: IDBObjectStore) => IDBRequest;
  fallback: T;
}

interface StoredIndexes {
  itemIds: Set<number>;
  imageSummaries: Map<string, OfflineImageSummary>;
}

const OWNER_KEY = 'owner';
const NO_STATS: OfflineStats = { items: 0, itemsWithImages: 0, imageBytes: 0 };

@Injectable({ providedIn: 'root' })
export class OfflineLibrary {
  private static readonly DB = 'sfr-offline';
  private static readonly VERSION = 1;

  private readonly statsState = signal<OfflineStats>(NO_STATS);
  private readonly imageUrlsState = signal<ReadonlySet<string>>(new Set());
  private readonly readyState = signal(false);
  readonly stats: Signal<OfflineStats> = this.statsState.asReadonly();
  readonly imageUrls: Signal<ReadonlySet<string>> = this.imageUrlsState.asReadonly();
  /** True once the first load published what the device holds, or found no database to load. */
  readonly ready: Signal<boolean> = this.readyState.asReadonly();

  private db: Promise<IDBDatabase | null> | null = null;
  private claiming: { userId: number; done: Promise<void> } | null = null;
  private itemIds = new Set<number>();
  private imageSummaries = new Map<string, OfflineImageSummary>();

  async ensureOpen(): Promise<void> {
    await this.open();
  }

  async findOwner(): Promise<number | null> {
    const record = await this.read<OwnerRecord>('meta', OWNER_KEY);
    return record?.userId ?? null;
  }

  /** Concurrent claims for one account share one, so a second wipe never lands after the first claim wrote. */
  claimFor(userId: number): Promise<void> {
    if (this.claiming?.userId !== userId) {
      const after = this.claiming?.done ?? Promise.resolve();
      const done = after.then(() => this.claimNow(userId));
      const claim = { userId, done };
      this.claiming = claim;
      void done.finally(() => {
        if (this.claiming === claim) this.claiming = null;
      });
    }
    return this.claiming.done;
  }

  /** Picks up what another tab stored since this one loaded. */
  async reload(): Promise<void> {
    const database = await this.open();
    if (database) await this.load(database);
  }

  async listItems(): Promise<OfflineItem[]> {
    const database = await this.open();
    if (!database) return [];
    return this.request<OfflineItem[]>(database, {
      name: 'items',
      mode: 'readonly',
      action: (store) => store.getAll(),
      fallback: [],
    });
  }

  async isStored(entryId: number): Promise<boolean> {
    await this.open();
    return this.itemIds.has(entryId);
  }

  findItem(entryId: number): Promise<OfflineItem | null> {
    return this.read<OfflineItem>('items', entryId);
  }

  async putItem(item: OfflineItem): Promise<void> {
    await this.write('items', item);
    this.itemIds.add(item.entryId);
    this.publish();
  }

  findBody(entryId: number): Promise<OfflineBody | null> {
    return this.read<OfflineBody>('bodies', entryId);
  }

  putBody(body: OfflineBody): Promise<void> {
    return this.write('bodies', body);
  }

  findArticle(entryId: number): Promise<OfflineArticle | null> {
    return this.read<OfflineArticle>('articles', entryId);
  }

  putArticle(article: OfflineArticle): Promise<void> {
    return this.write('articles', article);
  }

  findImage(url: string): Promise<OfflineImage | null> {
    return this.read<OfflineImage>('images', url);
  }

  async putImage(image: OfflineImage): Promise<void> {
    await this.write('images', image);
    this.imageSummaries.set(image.url, { size: image.size, entryIds: image.entryIds });
    this.publish();
  }

  async findImageSummary(url: string): Promise<OfflineImageSummary | null> {
    await this.open();
    return this.imageSummaries.get(url) ?? null;
  }

  async listImageSummaries(): Promise<Map<string, OfflineImageSummary>> {
    await this.open();
    return new Map(this.imageSummaries);
  }

  async listImageUrls(): Promise<string[]> {
    const database = await this.open();
    if (!database) return [];
    return this.request<string[]>(database, {
      name: 'images',
      mode: 'readonly',
      action: (store) => store.getAllKeys() as IDBRequest<string[]>,
      fallback: [],
    });
  }

  async removeEntry(entryId: number): Promise<void> {
    const database = await this.open();
    if (!database) return;
    const ownedUrls = [...this.imageSummaries]
      .filter(([, summary]) => summary.entryIds.includes(entryId))
      .map(([url]) => url);
    await new Promise<void>((resolve) => {
      const tx = database.transaction(['items', 'bodies', 'articles', 'images'], 'readwrite');
      tx.objectStore('items').delete(entryId);
      tx.objectStore('bodies').delete(entryId);
      tx.objectStore('articles').delete(entryId);
      const images = tx.objectStore('images');
      for (const url of ownedUrls) {
        const read = images.get(url);
        read.onsuccess = () => {
          const image = read.result as OfflineImage | undefined;
          if (!image) return;
          const remaining = image.entryIds.filter((id) => id !== entryId);
          if (remaining.length === 0) images.delete(url);
          else images.put({ ...image, entryIds: remaining });
        };
      }
      tx.oncomplete = () => resolve();
      tx.onerror = () => resolve();
      tx.onabort = () => resolve();
    });
    this.itemIds.delete(entryId);
    for (const [url, summary] of this.imageSummaries) {
      if (!summary.entryIds.includes(entryId)) continue;
      const remaining = summary.entryIds.filter((id) => id !== entryId);
      if (remaining.length === 0) this.imageSummaries.delete(url);
      else this.imageSummaries.set(url, { ...summary, entryIds: remaining });
    }
    this.publish();
  }

  async removeImage(url: string): Promise<void> {
    await this.remove('images', url);
    this.imageSummaries.delete(url);
    this.publish();
  }

  async wipe(): Promise<void> {
    const database = await this.open();
    if (!database) return;
    await new Promise<void>((resolve) => {
      const names: StoreName[] = ['meta', 'items', 'bodies', 'articles', 'images'];
      const tx = database.transaction(names, 'readwrite');
      for (const name of names) tx.objectStore(name).clear();
      tx.oncomplete = () => resolve();
      tx.onerror = () => resolve();
      tx.onabort = () => resolve();
    });
    this.itemIds = new Set();
    this.imageSummaries = new Map();
    this.publish();
  }

  private async claimNow(userId: number): Promise<void> {
    const owner = await this.findOwner();
    if (owner === userId) return;
    await this.wipe();
    await this.write('meta', { key: OWNER_KEY, userId } satisfies OwnerRecord);
  }

  private publish(): void {
    const counted = new Set<number>();
    let imageBytes = 0;
    for (const summary of this.imageSummaries.values()) {
      imageBytes += summary.size;
      for (const entryId of summary.entryIds) counted.add(entryId);
    }
    let itemsWithImages = 0;
    for (const entryId of this.itemIds) if (counted.has(entryId)) itemsWithImages++;
    this.statsState.set({ items: this.itemIds.size, itemsWithImages, imageBytes });
    if (!this.isPublishedUrlSet(this.imageSummaries)) {
      this.imageUrlsState.set(new Set(this.imageSummaries.keys()));
    }
  }

  /** A new set re-runs every stored-image lookup on screen, so it goes out only when a url came or went. */
  private isPublishedUrlSet(summaries: ReadonlyMap<string, OfflineImageSummary>): boolean {
    const published = this.imageUrlsState();
    return (
      published.size === summaries.size && [...summaries.keys()].every((url) => published.has(url))
    );
  }

  private async read<T>(name: StoreName, key: IDBValidKey): Promise<T | null> {
    const database = await this.open();
    if (!database) return null;
    const record = await this.request<T | undefined>(database, {
      name,
      mode: 'readonly',
      action: (store) => store.get(key),
      fallback: undefined,
    });
    return record ?? null;
  }

  private async write(name: StoreName, record: unknown): Promise<void> {
    const database = await this.open();
    if (!database) return;
    await this.request(database, {
      name,
      mode: 'readwrite',
      action: (store) => store.put(record),
      fallback: undefined,
    });
  }

  private async remove(name: StoreName, key: IDBValidKey): Promise<void> {
    const database = await this.open();
    if (!database) return;
    await this.request(database, {
      name,
      mode: 'readwrite',
      action: (store) => store.delete(key),
      fallback: undefined,
    });
  }

  private request<T>(database: IDBDatabase, plan: RequestPlan<T>): Promise<T> {
    const { name, mode, action, fallback } = plan;
    return new Promise((resolve) => {
      try {
        const tx = database.transaction(name, mode);
        const request = action(tx.objectStore(name));
        tx.oncomplete = () => resolve(request.result as T);
        tx.onerror = () => resolve(fallback);
        tx.onabort = () => resolve(fallback);
      } catch {
        resolve(fallback);
      }
    });
  }

  private open(): Promise<IDBDatabase | null> {
    if (this.db) return this.db;
    this.db = new Promise((resolve) => {
      if (typeof indexedDB === 'undefined') return resolve(null);
      const request = indexedDB.open(OfflineLibrary.DB, OfflineLibrary.VERSION);
      request.onupgradeneeded = () => {
        const database = request.result;
        database.createObjectStore('meta', { keyPath: 'key' });
        database.createObjectStore('items', { keyPath: 'entryId' });
        database.createObjectStore('bodies', { keyPath: 'entryId' });
        database.createObjectStore('articles', { keyPath: 'entryId' });
        database.createObjectStore('images', { keyPath: 'url' });
      };
      request.onblocked = () => resolve(null);
      request.onsuccess = () => {
        const database = request.result;
        database.onversionchange = () => {
          database.close();
          this.db = null;
        };
        database.onclose = () => {
          this.db = null;
        };
        void this.load(database)
          .catch(() => undefined)
          .then(() => resolve(database));
      };
      request.onerror = () => resolve(null);
    });
    void this.db.then(() => this.readyState.set(true));
    return this.db;
  }

  private async load(database: IDBDatabase): Promise<void> {
    const indexes = await this.readIndexesDroppingOrphans(database);
    this.itemIds = indexes.itemIds;
    this.imageSummaries = indexes.imageSummaries;
    this.publish();
  }

  /** One transaction, so no other tab can store an item between reading the items and dropping its images. */
  private readIndexesDroppingOrphans(database: IDBDatabase): Promise<StoredIndexes> {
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
}
