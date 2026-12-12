import { Injectable, Signal, computed, signal } from '@angular/core';
import {
  OfflineArticle,
  OfflineBody,
  ImageToStore,
  OfflineImage,
  OfflineImageSummary,
  OfflineItem,
  OfflineLinkArticle,
  OfflineStats,
} from './offline-records';
import { whenTransactionEnds } from '../../core/indexed-db';
import { ReaderArticle } from '../../reader/reader-content';
import { OfflineDatabase, STORE_NAMES } from './offline-database';
import * as linkArticles from './link-articles';
import { dropOwner, readIndexesDroppingOrphans } from './stored-indexes';
import { hasSameMembers } from './same-members';

interface OwnerRecord {
  key: 'owner';
  userId: number;
}

const OWNER_KEY = 'owner';

@Injectable({ providedIn: 'root' })
export class OfflineLibrary {
  private readonly database = new OfflineDatabase((database) => this.load(database));
  private readonly itemIds = signal<ReadonlySet<number>>(new Set());
  private readonly imageSummaries = signal<ReadonlyMap<string, OfflineImageSummary>>(new Map());
  readonly stats: Signal<OfflineStats> = computed(() =>
    countStats(this.itemIds(), this.imageSummaries()),
  );
  /** A new set re-runs every stored-image lookup on screen, so it goes out only when a url came or went. */
  readonly imageUrls: Signal<ReadonlySet<string>> = computed(
    () => new Set(this.imageSummaries().keys()),
    { equal: hasSameMembers },
  );
  readonly compressedImageUrls: Signal<ReadonlySet<string>> = computed(
    () =>
      new Set(
        [...this.imageSummaries().values()]
          .filter((summary) => summary.compressed)
          .map((summary) => summary.url),
      ),
    { equal: hasSameMembers },
  );
  /** True once the first load published what the device holds, or found no database to load. */
  readonly ready: Signal<boolean> = this.database.ready;

  private claiming: { userId: number; done: Promise<void> } | null = null;

  async ensureOpen(): Promise<void> {
    await this.open();
  }

  async findOwner(): Promise<number | null> {
    const record = await this.database.read<OwnerRecord>('meta', OWNER_KEY);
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
    return this.database.request<OfflineItem[]>({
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
    return this.database.read<OfflineItem>('items', entryId);
  }

  putItem(item: OfflineItem): Promise<void> {
    return this.putItems([item]);
  }

  async putItems(items: readonly OfflineItem[]): Promise<void> {
    if (items.length === 0) return;
    await this.database.write('items', ...items);
    this.itemIds.update((ids) => {
      const stored = new Set(ids);
      for (const item of items) stored.add(item.entryId);
      return stored;
    });
  }

  findBody(entryId: number): Promise<OfflineBody | null> {
    return this.database.read<OfflineBody>('bodies', entryId);
  }

  putBody(body: OfflineBody): Promise<void> {
    return this.database.write('bodies', body);
  }

  findArticle(entryId: number): Promise<OfflineArticle | null> {
    return this.database.read<OfflineArticle>('articles', entryId);
  }

  putArticle(article: OfflineArticle): Promise<void> {
    return this.database.write('articles', article);
  }

  findLinkArticle(url: string): Promise<OfflineLinkArticle | null> {
    return linkArticles.findLinkArticle(this.database, url);
  }

  putLinkArticle(article: OfflineLinkArticle): Promise<void> {
    return linkArticles.putLinkArticle(this.database, article);
  }

  addLinkArticleOwner(url: string, entryId: number): Promise<void> {
    return linkArticles.addLinkArticleOwner(this.database, url, entryId);
  }

  replaceLinkArticleContent(
    url: string,
    content: ReaderArticle,
    readerVersion: string | null,
  ): Promise<void> {
    return linkArticles.replaceLinkArticleContent(this.database, url, { content, readerVersion });
  }

  findImage(url: string): Promise<OfflineImage | null> {
    return this.database.read<OfflineImage>('images', url);
  }

  async putImage(
    { compressed, ...image }: ImageToStore,
    entryIds: readonly number[],
  ): Promise<void> {
    const summary: OfflineImageSummary = {
      url: image.url,
      size: image.bytes.byteLength,
      entryIds: [...entryIds],
      ...(compressed && { compressed }),
    };
    const stored = await this.database.transact({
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
    const owned = await this.database.transact({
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
      ['items', 'bodies', 'articles', 'imageSummaries', 'images', 'linkArticles'],
      'readwrite',
    );
    linkArticles.dropLinkArticleOwner(tx.objectStore('linkArticles'), entryId);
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
    const removed = await this.database.transact({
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
    const tx = database.transaction(STORE_NAMES, 'readwrite');
    for (const name of STORE_NAMES) tx.objectStore(name).clear();
    await whenTransactionEnds(tx);
    this.itemIds.set(new Set());
    this.imageSummaries.set(new Map());
  }

  private async claimNow(userId: number): Promise<void> {
    const owner = await this.findOwner();
    if (owner === userId) return;
    await this.wipe();
    await this.database.write('meta', { key: OWNER_KEY, userId } satisfies OwnerRecord);
  }

  private changeSummaries(mutate: (summaries: Map<string, OfflineImageSummary>) => void): void {
    this.imageSummaries.update((summaries) => {
      const changed = new Map(summaries);
      mutate(changed);
      return changed;
    });
  }

  private open(): Promise<IDBDatabase | null> {
    return this.database.open();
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
