import { useFreshIndexedDatabase } from '../../../../testing/fake-indexeddb-testing';
import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { ReaderOutputVersion } from '../../../core/http/reader-output-version';
import { ReaderCacheService } from './reader-cache.service';
import { ReaderArticle } from '../../models';

function article(url: string): ReaderArticle {
  return {
    status: 'ok',
    url,
    title: 'T',
    byline: null,
    siteName: null,
    siteIconUrl: null,
    contentHtml: '<p>body</p>',
    excerpt: null,
    paywalled: false,
    originalHero: null,
    extractedAt: '2026-07-23T00:00:00Z',
  };
}

/** A reader tab from before a schema bump, holding the database at an older version. */
function staleTabConnection(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const testRequest = indexedDB.open('sfr-reader', 1);
    testRequest.onsuccess = () => resolve(testRequest.result);
    testRequest.onerror = () => reject(testRequest.error);
  });
}

/** A database from before the cache knew accounts, holding one article. */
function storeAccountlessRecord(): Promise<void> {
  return new Promise((resolve, reject) => {
    const opening = indexedDB.open('sfr-reader', 31);
    opening.onupgradeneeded = () => {
      const store = opening.result.createObjectStore('articles', { keyPath: 'key' });
      store.createIndex('cachedAt', 'cachedAt');
      store.put({ key: 1, article: article('https://x/1'), cachedAt: 1, readerVersion: 'v1' });
    };
    opening.onsuccess = () => {
      opening.result.close();
      resolve();
    };
    opening.onerror = () => reject(opening.error);
  });
}

function countRecords(): Promise<number> {
  return new Promise((resolve, reject) => {
    const opening = indexedDB.open('sfr-reader');
    opening.onsuccess = () => {
      const database = opening.result;
      const count = database.transaction('articles').objectStore('articles').count();
      count.onsuccess = () => {
        database.close();
        resolve(count.result);
      };
    };
    opening.onerror = () => reject(opening.error);
  });
}

function within<T>(ms: number, promise: Promise<T>): Promise<T> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const expired = new Promise<never>((_, reject) => {
    timer = setTimeout(() => reject(new Error(`still pending after ${ms} ms`)), ms);
  });
  return Promise.race([promise, expired]).finally(() => clearTimeout(timer));
}

describe('ReaderCacheService', () => {
  useFreshIndexedDatabase();

  let cache: ReaderCacheService;
  let readerVersion: ReaderOutputVersion;
  let userId: WritableSignal<number | null>;

  beforeEach(async () => {
    TestBed.resetTestingModule();
    userId = signal<number | null>(1);
    TestBed.configureTestingModule({ providers: [provideAccountIdentity(userId)] });
    cache = TestBed.inject(ReaderCacheService);
    readerVersion = TestBed.inject(ReaderOutputVersion);
    readerVersion.current.set('v1');
  });

  it('answers a miss when a stale tab blocks the schema upgrade, instead of waiting for it', async () => {
    const staleTab = await staleTabConnection();
    staleTab.onversionchange = () => undefined; // the old code never closes on versionchange
    await expect(within(500, cache.get(1))).resolves.toBeNull();
    staleTab.close();
  });

  it('closes its own connection when a newer schema asks, so the newer tab can upgrade', async () => {
    await cache.get(1);
    const newerTabUpgrade = new Promise<number>((resolve, reject) => {
      const testRequest = indexedDB.open('sfr-reader', 1_000);
      testRequest.onblocked = () => reject(new Error('blocked by the cache connection'));
      testRequest.onsuccess = () => {
        resolve(testRequest.result.version);
        testRequest.result.close();
      };
      testRequest.onerror = () => reject(testRequest.error);
    });
    await expect(within(500, newerTabUpgrade)).resolves.toBe(1_000);
  });

  it('returns null on a miss and the article on a hit under the current reader-output version', async () => {
    expect(await cache.get(1)).toBeNull();
    await cache.put(1, article('https://x/1'));
    expect((await cache.get(1))?.url).toBe('https://x/1');
  });

  it('keeps a signed URL apart from the entry with the same numbers', async () => {
    await cache.put('url:https://x/story', article('https://x/story'));
    expect((await cache.get('url:https://x/story'))?.url).toBe('https://x/story');
    expect(await cache.get(7)).toBeNull();
  });

  describe('per account (#2999)', () => {
    const LINK = 'url:https://x/story';

    it('misses the entry and the link page another account cached, and leaves them to it', async () => {
      await cache.put(1, article('https://x/1'));
      await cache.put(LINK, article('https://x/story'));

      userId.set(2);
      expect(await cache.get(1)).toBeNull();
      expect(await cache.get(LINK)).toBeNull();

      userId.set(1);
      expect((await cache.get(1))?.url).toBe('https://x/1');
      expect((await cache.get(LINK))?.url).toBe('https://x/story');
    });

    it('overwrites and deletes only its own copy', async () => {
      await cache.put(LINK, article('https://x/first'));

      userId.set(2);
      await cache.put(LINK, article('https://x/second'));
      expect((await cache.get(LINK))?.url).toBe('https://x/second');
      await cache.delete(LINK);
      expect(await cache.get(LINK)).toBeNull();

      userId.set(1);
      expect((await cache.get(LINK))?.url).toBe('https://x/first');
    });

    it('writes for the account that asked, though it changes before the database opens', async () => {
      const writing = cache.put(1, article('https://x/1'));
      userId.set(2);
      await writing;

      expect(await cache.get(1)).toBeNull();
      userId.set(1);
      expect(await cache.get(1)).not.toBeNull();
    });

    it('neither reads, writes nor deletes without a known account', async () => {
      await cache.put(1, article('https://x/1'));

      userId.set(null);
      expect(await cache.get(1)).toBeNull();
      await cache.put(2, article('https://x/2'));
      await cache.delete(1);

      expect(await countRecords()).toBe(1);
    });

    it('drops the records from before accounts were known', async () => {
      await storeAccountlessRecord();

      expect(await cache.get(1)).toBeNull();
      expect(await countRecords()).toBe(0);
    });
  });

  it('misses an article cached under another reader-output version', async () => {
    await cache.put(1, article('https://x/1'));
    readerVersion.current.set('v2');
    expect(await cache.get(1)).toBeNull();
  });

  it('misses while the current reader-output version is still unknown', async () => {
    await cache.put(1, article('https://x/1'));
    readerVersion.current.set(null);
    expect(await cache.get(1)).toBeNull();
  });

  it('evicts the oldest entry past the LRU cap', async () => {
    for (let index = 1; index <= ReaderCacheService.MAX_ENTRIES + 1; index++) {
      await cache.put(index, article('https://x/' + index));
    }
    // The very first inserted entry was evicted; the newest remains.
    expect(await cache.get(1)).toBeNull();
    expect(await cache.get(ReaderCacheService.MAX_ENTRIES + 1)).not.toBeNull();
  });

  it('deletes a cached entry, leaving a later get a miss', async () => {
    await cache.put(1, article('https://x/1'));
    expect(await cache.get(1)).not.toBeNull();
    await cache.delete(1);
    expect(await cache.get(1)).toBeNull();
  });

  it('treats deleting an absent entry as a no-op', async () => {
    await expect(cache.delete(999)).resolves.toBeUndefined();
  });
});
