import { Injectable, inject } from '@angular/core';
import { AccountIdentity } from '../../../core/auth/account-identity';
import { ReaderOutputVersion } from '../../../core/http/reader-output-version';
import { openDatabase } from '../../../core/indexed-db';
import { ReaderArticle } from '../../models';
import { SignedUrl } from '../../query/link-param';

/** What the reader shows: an entry's own page (its id), or a signed URL's page. */
export type ReaderTarget = number | SignedUrl;

export type ReaderCacheKey = number | `url:${string}`;

export function readerCacheKey(target: ReaderTarget): ReaderCacheKey {
  return typeof target === 'number' ? target : `url:${target.url}`;
}

interface CacheRecord {
  userId: number;
  key: ReaderCacheKey;
  article: ReaderArticle;
  cachedAt: number;
  readerVersion: string;
}

/**
 * Persistent, size-capped cache of extracted articles. Only
 * successful extractions are stored (failures should be retryable). An article
 * extracted under another reader-output version than the backend's current one
 * misses; VERSION is only the schema of the store itself. Every record belongs
 * to the account that loaded it; without a known account nothing is cached.
 */
@Injectable({ providedIn: 'root' })
export class ReaderCacheService {
  static readonly MAX_ENTRIES = 100;
  private static readonly DB = 'sfr-reader';
  private static readonly STORE = 'articles';
  private static readonly VERSION = 32;

  private readonly readerVersion = inject(ReaderOutputVersion);
  private readonly identity = inject(AccountIdentity);
  private db: Promise<IDBDatabase | null> | null = null;
  /** Strictly monotonic clock so puts within the same millisecond keep insertion order. */
  private lastCachedAt = 0;

  async get(key: ReaderCacheKey): Promise<ReaderArticle | null> {
    const userId = this.identity.userId();
    const database = await this.open();
    if (!database || userId === null) return null;
    return new Promise((resolve) => {
      const tx = database.transaction(ReaderCacheService.STORE, 'readonly');
      const request = tx.objectStore(ReaderCacheService.STORE).get([userId, key]);
      request.onsuccess = () => resolve(this.current(request.result as CacheRecord | undefined));
      request.onerror = () => resolve(null);
    });
  }

  async put(key: ReaderCacheKey, article: ReaderArticle): Promise<void> {
    const userId = this.identity.userId();
    const readerVersion = this.readerVersion.current();
    const database = await this.open();
    if (!database || userId === null || readerVersion === null) return;
    this.lastCachedAt = Math.max(Date.now(), this.lastCachedAt + 1);
    const record: CacheRecord = {
      userId,
      key,
      article,
      cachedAt: this.lastCachedAt,
      readerVersion,
    };
    await new Promise<void>((resolve) => {
      const tx = database.transaction(ReaderCacheService.STORE, 'readwrite');
      tx.objectStore(ReaderCacheService.STORE).put(record);
      tx.oncomplete = () => resolve();
      tx.onerror = () => resolve();
    });
    await this.evict(database);
  }

  async delete(key: ReaderCacheKey): Promise<void> {
    const userId = this.identity.userId();
    const database = await this.open();
    if (!database || userId === null) return;
    await new Promise<void>((resolve) => {
      const tx = database.transaction(ReaderCacheService.STORE, 'readwrite');
      tx.objectStore(ReaderCacheService.STORE).delete([userId, key]);
      tx.oncomplete = () => resolve();
      tx.onerror = () => resolve();
    });
  }

  private current(record: CacheRecord | undefined): ReaderArticle | null {
    const version = this.readerVersion.current();
    return record?.readerVersion === version ? record.article : null;
  }

  private async evict(database: IDBDatabase): Promise<void> {
    await new Promise<void>((resolve) => {
      const tx = database.transaction(ReaderCacheService.STORE, 'readwrite');
      const store = tx.objectStore(ReaderCacheService.STORE);
      const countRequest = store.count();
      countRequest.onsuccess = () => {
        const over = countRequest.result - ReaderCacheService.MAX_ENTRIES;
        if (over <= 0) return;
        // Oldest-first via the cachedAt index; delete the surplus.
        let removed = 0;
        store.index('cachedAt').openCursor().onsuccess = (event) => {
          const cursor = (event.target as IDBRequest<IDBCursorWithValue | null>).result;
          if (!cursor || removed >= over) return;
          cursor.delete();
          removed++;
          cursor.continue();
        };
      };
      tx.oncomplete = () => resolve();
      tx.onerror = () => resolve();
    });
  }

  private open(): Promise<IDBDatabase | null> {
    if (this.db) return this.db;
    this.db = openDatabase({
      name: ReaderCacheService.DB,
      version: ReaderCacheService.VERSION,
      upgrade: (database) => {
        // Bumping VERSION drops the old store — the schema-version cache-bust.
        if (database.objectStoreNames.contains(ReaderCacheService.STORE)) {
          database.deleteObjectStore(ReaderCacheService.STORE);
        }
        const store = database.createObjectStore(ReaderCacheService.STORE, {
          keyPath: ['userId', 'key'],
        });
        store.createIndex('cachedAt', 'cachedAt');
      },
      // An open the old-schema tab blocked restores the cache once that tab closes (#814).
      opened: (database) => {
        this.db = Promise.resolve(database);
      },
      released: () => {
        this.db = null;
      },
    });
    return this.db;
  }
}
