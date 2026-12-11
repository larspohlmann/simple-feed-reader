import { Injectable, Signal, computed, signal } from '@angular/core';
import {
  OfflineArticle,
  OfflineBody,
  OfflineImage,
  OfflineImageSummary,
  OfflineItem,
  OfflineStats,
} from './offline-records';
import { openDatabase, settled, whenTransactionEnds } from '../../core/indexed-db';
import { dropOwner, readIndexesDroppingOrphans } from './stored-indexes';

type StoreName = 'meta' | 'items' | 'bodies' | 'articles' | 'images' | 'imageSummaries';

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

interface TransactionPlan<T> {
  stores: StoreName | StoreName[];
  work: (tx: IDBTransaction) => void;
  outcome: () => T;
  fallback: T;
}

const OWNER_KEY = 'owner';

@Injectable({ providedIn: 'root' })
export class OfflineLibrary {
  private static readonly DB = 'sfr-offline';
  private static readonly VERSION = 2;

  private readonly itemIds = signal<ReadonlySet<number>>(new Set());
  private readonly imageSummaries = signal<ReadonlyMap<string, OfflineImageSummary>>(new Map());
  private readonly readyState = signal(false);
  readonly stats: Signal<OfflineStats> = computed(() =>
    countStats(this.itemIds(), this.imageSummaries()),
  );
  /** A new set re-runs every stored-image lookup on screen, so it goes out only when a url came or went. */
  readonly imageUrls: Signal<ReadonlySet<string>> = computed(
    () => new Set(this.imageSummaries().keys()),
    { equal: hasSameMembers },
  );
  /** True once the first load published what the device holds, or found no database to load. */
  readonly ready: Signal<boolean> = this.readyState.asReadonly();

  private db: Promise<IDBDatabase | null> | null = null;
  private claiming: { userId: number; done: Promise<void> } | null = null;

  async ensureOpen(): Promise<void> {
    await this.open();
  }

  async findOwner(): Promise<number | null> {
    const record = await this.read<OwnerRecord>('meta', OWNER_KEY);
    return record?.userId ?? null;
  }

  /** Concurrent claims for one account share one, so a second wipe never lands after the first claim wrote. */
  claimFor(userId: number): Promise<void> {
    if (this.claiming?.userId === userId) return this.claiming.done;
    const previous = this.claiming?.done ?? Promise.resolve();
    const done: Promise<void> = previous
      .then(() => this.claimNow(userId))
      .finally(() => {
        if (this.claiming?.done === done) this.claiming = null;
      });
    this.claiming = { userId, done };
    return done;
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
    return this.itemIds().has(entryId);
  }

  findItem(entryId: number): Promise<OfflineItem | null> {
    return this.read<OfflineItem>('items', entryId);
  }

  putItem(item: OfflineItem): Promise<void> {
    return this.putItems([item]);
  }

  async putItems(items: readonly OfflineItem[]): Promise<void> {
    if (items.length === 0) return;
    await this.write('items', ...items);
    this.itemIds.update((ids) => {
      const stored = new Set(ids);
      for (const item of items) stored.add(item.entryId);
      return stored;
    });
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

  async putImage(image: OfflineImage, entryIds: readonly number[]): Promise<void> {
    const summary: OfflineImageSummary = {
      url: image.url,
      size: image.bytes.byteLength,
      entryIds: [...entryIds],
    };
    const stored = await this.transact({
      stores: ['images', 'imageSummaries'],
      work: (tx) => {
        tx.objectStore('images').put(image);
        tx.objectStore('imageSummaries').put(summary);
      },
      outcome: () => true,
      fallback: false,
    });
    if (stored) this.changeSummaries((summaries) => summaries.set(summary.url, summary));
  }

  async addImageOwner(url: string, entryId: number): Promise<void> {
    let written: OfflineImageSummary | null = null;
    const owned = await this.transact({
      stores: 'imageSummaries',
      work: (tx) => {
        const summaries = tx.objectStore('imageSummaries');
        const read = summaries.get(url);
        read.onsuccess = () => {
          const summary = read.result as OfflineImageSummary | undefined;
          if (!summary || summary.entryIds.includes(entryId)) return;
          written = { ...summary, entryIds: [...summary.entryIds, entryId] };
          summaries.put(written);
        };
      },
      outcome: () => written,
      fallback: null,
    });
    if (owned) this.changeSummaries((summaries) => summaries.set(url, owned));
  }

  async findImageSummary(url: string): Promise<OfflineImageSummary | null> {
    await this.open();
    return this.imageSummaries().get(url) ?? null;
  }

  async listImageSummaries(): Promise<Map<string, OfflineImageSummary>> {
    await this.open();
    return new Map(this.imageSummaries());
  }

  async removeEntry(entryId: number): Promise<void> {
    const database = await this.open();
    if (!database) return;
    const ownedUrls = [...this.imageSummaries()]
      .filter(([, summary]) => summary.entryIds.includes(entryId))
      .map(([url]) => url);
    const tx = database.transaction(
      ['items', 'bodies', 'articles', 'imageSummaries', 'images'],
      'readwrite',
    );
    tx.objectStore('items').delete(entryId);
    tx.objectStore('bodies').delete(entryId);
    tx.objectStore('articles').delete(entryId);
    const summaries = tx.objectStore('imageSummaries');
    const images = tx.objectStore('images');
    for (const url of ownedUrls) {
      const read = summaries.get(url);
      read.onsuccess = () => {
        const summary = read.result as OfflineImageSummary | undefined;
        if (!summary) return;
        const owned = dropOwner(summary, entryId);
        if (owned) {
          summaries.put(owned);
        } else {
          summaries.delete(url);
          images.delete(url);
        }
      };
    }
    await whenTransactionEnds(tx);
    this.itemIds.update((ids) => {
      const remaining = new Set(ids);
      remaining.delete(entryId);
      return remaining;
    });
    this.changeSummaries((remaining) => {
      for (const [url, summary] of remaining) {
        if (!summary.entryIds.includes(entryId)) continue;
        const owned = dropOwner(summary, entryId);
        if (owned === null) remaining.delete(url);
        else remaining.set(url, owned);
      }
    });
  }

  async removeImages(urls: readonly string[]): Promise<void> {
    if (urls.length === 0) return;
    const removed = await this.transact({
      stores: ['images', 'imageSummaries'],
      work: (tx) => {
        const images = tx.objectStore('images');
        const summaries = tx.objectStore('imageSummaries');
        for (const url of urls) {
          images.delete(url);
          summaries.delete(url);
        }
      },
      outcome: () => true,
      fallback: false,
    });
    if (removed) this.changeSummaries((remaining) => urls.forEach((url) => remaining.delete(url)));
  }

  async wipe(): Promise<void> {
    const database = await this.open();
    if (!database) return;
    const names: StoreName[] = ['meta', 'items', 'bodies', 'articles', 'images', 'imageSummaries'];
    const tx = database.transaction(names, 'readwrite');
    for (const name of names) tx.objectStore(name).clear();
    await whenTransactionEnds(tx);
    this.itemIds.set(new Set());
    this.imageSummaries.set(new Map());
  }

  private async claimNow(userId: number): Promise<void> {
    const owner = await this.findOwner();
    if (owner === userId) return;
    await this.wipe();
    await this.write('meta', { key: OWNER_KEY, userId } satisfies OwnerRecord);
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

  private async write(name: StoreName, ...records: unknown[]): Promise<void> {
    const database = await this.open();
    if (!database) return;
    try {
      const tx = database.transaction(name, 'readwrite');
      const store = tx.objectStore(name);
      for (const record of records) store.put(record);
      await whenTransactionEnds(tx);
    } catch {
      return;
    }
  }

  private async transact<T>(plan: TransactionPlan<T>): Promise<T> {
    const { stores, work, outcome, fallback } = plan;
    const database = await this.open();
    if (!database) return fallback;
    try {
      const tx = database.transaction(stores, 'readwrite');
      work(tx);
      return await settled(tx, outcome, fallback);
    } catch {
      return fallback;
    }
  }

  private changeSummaries(mutate: (summaries: Map<string, OfflineImageSummary>) => void): void {
    this.imageSummaries.update((summaries) => {
      const changed = new Map(summaries);
      mutate(changed);
      return changed;
    });
  }

  private request<T>(database: IDBDatabase, plan: RequestPlan<T>): Promise<T> {
    const { name, mode, action, fallback } = plan;
    try {
      const tx = database.transaction(name, mode);
      const request = action(tx.objectStore(name));
      return settled(tx, () => request.result as T, fallback);
    } catch {
      return Promise.resolve(fallback);
    }
  }

  private open(): Promise<IDBDatabase | null> {
    if (this.db) return this.db;
    this.db = openDatabase({
      name: OfflineLibrary.DB,
      version: OfflineLibrary.VERSION,
      upgrade: (database, oldVersion) => {
        if (oldVersion < 1) {
          database.createObjectStore('meta', { keyPath: 'key' });
          database.createObjectStore('items', { keyPath: 'entryId' });
          database.createObjectStore('bodies', { keyPath: 'entryId' });
          database.createObjectStore('articles', { keyPath: 'entryId' });
        }
        if (oldVersion < 2) {
          if (database.objectStoreNames.contains('images')) database.deleteObjectStore('images');
          database.createObjectStore('images', { keyPath: 'url' });
          database.createObjectStore('imageSummaries', { keyPath: 'url' });
        }
      },
      opened: (database) => {
        database.onclose = () => {
          this.db = null;
        };
        return this.load(database).catch(() => undefined);
      },
      released: () => {
        this.db = null;
      },
    });
    void this.db.then(() => this.readyState.set(true));
    return this.db;
  }

  private async load(database: IDBDatabase): Promise<void> {
    const indexes = await readIndexesDroppingOrphans(database);
    this.itemIds.set(indexes.itemIds);
    this.imageSummaries.set(indexes.imageSummaries);
  }
}

function countStats(
  itemIds: ReadonlySet<number>,
  imageSummaries: ReadonlyMap<string, OfflineImageSummary>,
): OfflineStats {
  const counted = new Set<number>();
  let imageBytes = 0;
  for (const summary of imageSummaries.values()) {
    imageBytes += summary.size;
    for (const entryId of summary.entryIds) counted.add(entryId);
  }
  let itemsWithImages = 0;
  for (const entryId of itemIds) if (counted.has(entryId)) itemsWithImages++;
  return { items: itemIds.size, itemsWithImages, imageBytes };
}

function hasSameMembers(left: ReadonlySet<string>, right: ReadonlySet<string>): boolean {
  return left.size === right.size && [...left].every((url) => right.has(url));
}
