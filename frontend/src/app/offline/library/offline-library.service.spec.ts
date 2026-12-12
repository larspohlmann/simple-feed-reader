import { countValueReads, useFreshIndexedDatabase } from '../../../testing/fake-indexeddb-testing';
import { TestBed } from '@angular/core/testing';
import { forceCloseDatabase } from 'fake-indexeddb';
import { aReaderArticle } from '../../../testing/reader-content-testing';
import { TokenStore } from '../../core/auth/token.store';
import { ReaderArticle } from '../../reader/models';
import { OfflineLibrary } from './offline-library.service';
import { OfflineImage, OfflineItem, OfflineLinkArticle } from './offline-records';

const ARTICLE: ReaderArticle = aReaderArticle({ url: 'https://a.test', title: 'stored' });

function item(entryId: number): OfflineItem {
  return { entryId, entry: { id: entryId, isKept: true } as never, enteredAt: entryId * 10 };
}

function image(url: string, size = 4): OfflineImage {
  return { url, bytes: new ArrayBuffer(size), type: 'image/png' };
}

async function writeV1Library(): Promise<void> {
  const database = await new Promise<IDBDatabase>((resolve, reject) => {
    const request = indexedDB.open('sfr-offline', 1);
    request.onupgradeneeded = () => {
      const created = request.result;
      created.createObjectStore('meta', { keyPath: 'key' });
      created.createObjectStore('items', { keyPath: 'entryId' });
      created.createObjectStore('bodies', { keyPath: 'entryId' });
      created.createObjectStore('articles', { keyPath: 'entryId' });
      created.createObjectStore('images', { keyPath: 'url' });
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
  const stores = ['meta', 'items', 'bodies', 'images'];
  const tx = database.transaction(stores, 'readwrite');
  tx.objectStore('meta').put({ key: 'owner', userId: 7 });
  tx.objectStore('items').put(item(1));
  tx.objectStore('bodies').put({
    entryId: 1,
    detail: { contentHtml: null, chapters: [], transcript: null },
  });
  tx.objectStore('images').put({
    url: 'https://a.test/v1.png',
    bytes: new ArrayBuffer(4),
    type: 'image/png',
    size: 4,
    entryIds: [1],
  });
  await new Promise<void>((resolve, reject) => {
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error);
  });
  database.close();
}

function linkArticle(url: string, entryIds: number[]): OfflineLinkArticle {
  return {
    url,
    content: ARTICLE,
    readerVersion: 'v1',
    entryIds,
  };
}

async function writeV2Library(): Promise<void> {
  const database = await new Promise<IDBDatabase>((resolve, reject) => {
    const request = indexedDB.open('sfr-offline', 2);
    request.onupgradeneeded = () => {
      const created = request.result;
      for (const name of ['meta', 'items', 'bodies', 'articles']) {
        created.createObjectStore(name, { keyPath: name === 'meta' ? 'key' : 'entryId' });
      }
      created.createObjectStore('images', { keyPath: 'url' });
      created.createObjectStore('imageSummaries', { keyPath: 'url' });
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
  const tx = database.transaction('items', 'readwrite');
  tx.objectStore('items').put(item(1));
  await new Promise<void>((resolve, reject) => {
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error);
  });
  database.close();
}

describe('OfflineLibrary', () => {
  useFreshIndexedDatabase();

  let library: OfflineLibrary;

  beforeEach(() => {
    TestBed.resetTestingModule();
    library = TestBed.inject(OfflineLibrary);
  });

  afterEach(() => jest.restoreAllMocks());

  it('is ready once its first load lands, with the stored image urls already published', async () => {
    await library.putItem(item(1));
    await library.putImage(image('https://img.test/a.png'), [1]);
    TestBed.resetTestingModule();
    const reopened = TestBed.inject(OfflineLibrary);
    expect(reopened.ready()).toBe(false);

    await reopened.ensureOpen();

    expect(reopened.ready()).toBe(true);
    expect(reopened.imageUrls()).toEqual(new Set(['https://img.test/a.png']));
  });

  it('is ready without IndexedDB, so nothing waits on it forever', async () => {
    delete (globalThis as { indexedDB?: unknown }).indexedDB;

    await library.ensureOpen();

    expect(library.ready()).toBe(true);
  });

  it('round-trips an item and lists it', async () => {
    await library.putItem(item(1));
    await library.putItem(item(2));
    expect(await library.findItem(1)).toEqual(item(1));
    expect(await library.findItem(3)).toBeNull();
    expect((await library.listItems()).map((stored) => stored.entryId)).toEqual([1, 2]);
  });

  it('knows which entries it holds without reading them back', async () => {
    expect(await library.isStored(1)).toBe(false);
    await library.putItem(item(1));
    expect(await library.isStored(1)).toBe(true);
    await library.removeEntry(1);
    expect(await library.isStored(1)).toBe(false);
  });

  it('round-trips a body and an article', async () => {
    const detail = { contentHtml: '<p>x</p>', chapters: [], transcript: null };
    await library.putBody({ entryId: 1, detail });
    expect(await library.findBody(1)).toEqual({ entryId: 1, detail });
    expect(await library.findBody(2)).toBeNull();

    await library.putArticle({ entryId: 1, content: ARTICLE, readerVersion: 'v1' });
    expect(await library.findArticle(1)).toEqual({
      entryId: 1,
      content: ARTICLE,
      readerVersion: 'v1',
    });
    expect(await library.findArticle(2)).toBeNull();
  });

  it('round-trips an image and lists its url', async () => {
    await library.putImage(image('https://a.test/1.png', 8), [1]);
    const stored = await library.findImage('https://a.test/1.png');
    expect(stored?.bytes.byteLength).toBe(8);
    expect(stored?.type).toBe('image/png');
    expect([...library.imageUrls()]).toEqual(['https://a.test/1.png']);
    expect(await library.findImage('https://a.test/none.png')).toBeNull();
  });

  it('removeEntry deletes the item, body and article', async () => {
    await library.putItem(item(1));
    await library.putBody({
      entryId: 1,
      detail: { contentHtml: null, chapters: [], transcript: null },
    });
    await library.putArticle({ entryId: 1, content: ARTICLE, readerVersion: null });
    await library.removeEntry(1);
    expect(await library.findItem(1)).toBeNull();
    expect(await library.findBody(1)).toBeNull();
    expect(await library.findArticle(1)).toBeNull();
  });

  it('keeps an image another kept entry still owns', async () => {
    await library.putImage(image('https://a.test/shared.png'), [1, 2]);
    await library.removeEntry(1);
    expect((await library.findImageSummary('https://a.test/shared.png'))?.entryIds).toEqual([2]);
    await library.removeEntry(2);
    expect(await library.findImage('https://a.test/shared.png')).toBeNull();
  });

  it('lists and finds image sizes and owners without reading their bytes', async () => {
    await library.putImage(image('https://a.test/1.png', 6), [1, 2]);
    await library.putImage(image('https://a.test/2.png', 3), [2]);

    expect(await library.findImageSummary('https://a.test/1.png')).toEqual({
      url: 'https://a.test/1.png',
      size: 6,
      entryIds: [1, 2],
    });
    expect(await library.findImageSummary('https://a.test/none.png')).toBeNull();
    expect(await library.listImageSummaries()).toEqual(
      new Map([
        ['https://a.test/1.png', { url: 'https://a.test/1.png', size: 6, entryIds: [1, 2] }],
        ['https://a.test/2.png', { url: 'https://a.test/2.png', size: 3, entryIds: [2] }],
      ]),
    );
  });

  it('removeImages deletes the bytes and the summary of every url it is given', async () => {
    await library.putImage(image('https://a.test/1.png'), [1]);
    await library.putImage(image('https://a.test/2.png'), [2]);
    await library.putImage(image('https://a.test/3.png'), [3]);
    await library.removeImages(['https://a.test/1.png', 'https://a.test/2.png']);
    expect(await library.findImage('https://a.test/1.png')).toBeNull();
    expect(await library.findImage('https://a.test/2.png')).toBeNull();
    expect(await library.findImageSummary('https://a.test/1.png')).toBeNull();
    expect(await library.findImageSummary('https://a.test/2.png')).toBeNull();
    expect(await library.findImage('https://a.test/3.png')).not.toBeNull();
    expect(library.imageUrls()).toEqual(new Set(['https://a.test/3.png']));
  });

  it('removeImages keeps the urls listed when its transaction aborts', async () => {
    await library.putImage(image('https://a.test/1.png'), [1]);
    const original = IDBObjectStore.prototype.delete;
    jest.spyOn(IDBObjectStore.prototype, 'delete').mockImplementation(function (
      this: IDBObjectStore,
      ...arguments_: Parameters<IDBObjectStore['delete']>
    ) {
      const request = original.apply(this, arguments_);
      if (this.name === 'imageSummaries') this.transaction.abort();
      return request;
    });

    await library.removeImages(['https://a.test/1.png']);
    jest.restoreAllMocks();

    expect(library.imageUrls()).toEqual(new Set(['https://a.test/1.png']));
    expect(await library.findImage('https://a.test/1.png')).not.toBeNull();
  });

  it('claimFor keeps the data for the same user and wipes it for another', async () => {
    await library.claimFor(7);
    await library.putItem(item(1));
    await library.claimFor(7);
    expect(await library.findItem(1)).not.toBeNull();
    expect(await library.findOwner()).toBe(7);

    await library.claimFor(8);
    expect(await library.findItem(1)).toBeNull();
    expect(await library.findOwner()).toBe(8);
  });

  it('wipe clears every store and the owner', async () => {
    await library.claimFor(7);
    await library.putItem(item(1));
    await library.putImage(image('https://a.test/1.png'), [1]);
    await library.wipe();
    expect(await library.findOwner()).toBeNull();
    expect(await library.listItems()).toEqual([]);
    expect(library.imageUrls().size).toBe(0);
    expect(library.stats()).toEqual({ items: 0, itemsWithImages: 0, imageBytes: 0 });
  });

  it('stats count items, items owning an image, and the stored image bytes', async () => {
    await library.putItem(item(1));
    await library.putItem(item(2));
    await library.putItem(item(3));
    await library.putImage(image('https://a.test/1.png', 10), [1, 2]);
    await library.putImage(image('https://a.test/2.png', 5), [2]);
    expect(library.stats()).toEqual({ items: 3, itemsWithImages: 2, imageBytes: 15 });

    await library.removeEntry(2);
    expect(library.stats()).toEqual({ items: 2, itemsWithImages: 1, imageBytes: 10 });
  });

  it('loads stats and image urls from storage on the first open', async () => {
    await library.putItem(item(1));
    await library.putImage(image('https://a.test/1.png', 6), [1]);

    TestBed.resetTestingModule();
    const reopened = TestBed.inject(OfflineLibrary);
    await reopened.findOwner();
    expect(reopened.stats()).toEqual({ items: 1, itemsWithImages: 1, imageBytes: 6 });
    expect(reopened.imageUrls()).toEqual(new Set(['https://a.test/1.png']));
  });

  it('imageUrls reflects puts and removals', async () => {
    await library.putImage(image('https://a.test/1.png'), [1]);
    await library.putImage(image('https://a.test/2.png'), [2]);
    expect(library.imageUrls()).toEqual(new Set(['https://a.test/1.png', 'https://a.test/2.png']));
    await library.removeImages(['https://a.test/1.png']);
    await library.removeEntry(2);
    expect(library.imageUrls().size).toBe(0);
  });

  it('keeps the library when the token is cleared', async () => {
    const tokens = TestBed.inject(TokenStore);
    tokens.set('jwt');
    await library.putItem(item(1));
    tokens.clear();
    expect(await library.findItem(1)).not.toBeNull();
  });

  it('holds a write back until the first open has loaded the indexes', async () => {
    await library.putItem(item(1));
    TestBed.resetTestingModule();
    const fresh = TestBed.inject(OfflineLibrary);
    const internals = fresh as unknown as { load: (database: IDBDatabase) => Promise<void> };
    const load = internals.load.bind(fresh);
    let releaseLoad = (): void => undefined;
    const loadGate = new Promise<void>((resolve) => (releaseLoad = resolve));
    internals.load = async (database) => {
      await loadGate;
      await load(database);
    };
    const pause = (): Promise<void> => new Promise((resolve) => setTimeout(resolve, 20));

    const opening = fresh.findOwner();
    await pause();
    let written = false;
    const writing = fresh.putImage(image('https://a.test/1.png', 9), [1]).then(() => {
      written = true;
    });
    await pause();
    expect(written).toBe(false);

    releaseLoad();
    await Promise.all([opening, writing]);
    expect(fresh.stats()).toEqual({ items: 1, itemsWithImages: 1, imageBytes: 9 });
    expect(fresh.imageUrls()).toEqual(new Set(['https://a.test/1.png']));
  });

  it('resets stats and image urls when claimFor wipes for another user', async () => {
    await library.claimFor(7);
    await library.putItem(item(1));
    await library.putImage(image('https://a.test/1.png', 5), [1]);
    await library.claimFor(8);
    expect(library.stats()).toEqual({ items: 0, itemsWithImages: 0, imageBytes: 0 });
    expect(library.imageUrls().size).toBe(0);
  });

  it('drops itemsWithImages when an item loses its only image', async () => {
    await library.putItem(item(1));
    await library.putImage(image('https://a.test/1.png', 5), [1]);
    expect(library.stats().itemsWithImages).toBe(1);
    await library.removeImages(['https://a.test/1.png']);
    expect(library.stats()).toEqual({ items: 1, itemsWithImages: 0, imageBytes: 0 });
  });

  it('answers rather than hangs when its first load fails', async () => {
    await library.putItem(item(1));
    TestBed.resetTestingModule();
    const reopened = TestBed.inject(OfflineLibrary);
    const transaction = IDBDatabase.prototype.transaction;
    jest.spyOn(IDBDatabase.prototype, 'transaction').mockImplementation(function (
      this: IDBDatabase,
      ...transactionArguments
    ) {
      if ([transactionArguments[0]].flat().includes('imageSummaries')) {
        throw new DOMException('lost', 'UnknownError');
      }
      return transaction.apply(this, transactionArguments);
    });

    await expect(reopened.listItems()).resolves.toEqual([item(1)]);
    expect(reopened.ready()).toBe(true);
  });

  it('reopens after the browser closes its connection', async () => {
    await library.ensureOpen();
    const connection = await (
      library as unknown as { database: { open(): Promise<IDBDatabase | null> } }
    ).database.open();
    forceCloseDatabase(connection as never);

    await library.putItem(item(1));

    TestBed.resetTestingModule();
    expect(await TestBed.inject(OfflineLibrary).findItem(1)).toEqual(item(1));
  });

  it('removes an entry without reading the images of other entries', async () => {
    await library.putImage(image('https://a.test/1.png'), [1, 2]);
    await library.putImage(image('https://a.test/2.png'), [2]);
    await library.putImage(image('https://a.test/3.png'), [3]);
    const imageReads = countValueReads('images');
    const cursors = jest.spyOn(IDBObjectStore.prototype, 'openCursor');
    const reads = jest.spyOn(IDBObjectStore.prototype, 'get');

    await library.removeEntry(2);

    expect(cursors).not.toHaveBeenCalled();
    expect(imageReads()).toBe(0);
    expect(reads.mock.calls.map(([key]) => key).sort()).toEqual([
      'https://a.test/1.png',
      'https://a.test/2.png',
    ]);
    expect((await library.findImageSummary('https://a.test/1.png'))?.entryIds).toEqual([1]);
    expect(await library.findImage('https://a.test/2.png')).toBeNull();
    expect((await library.findImageSummary('https://a.test/3.png'))?.entryIds).toEqual([3]);
  });

  it('starts without reading a single image byte, the orphan sweep included', async () => {
    await library.putItem(item(1));
    await library.putImage(image('https://a.test/own.png'), [1]);
    await library.putImage(image('https://a.test/orphan.png'), [9]);
    TestBed.resetTestingModule();
    const imageReads = countValueReads('images');

    const reopened = TestBed.inject(OfflineLibrary);
    await reopened.ensureOpen();

    expect(imageReads()).toBe(0);
    expect(reopened.imageUrls()).toEqual(new Set(['https://a.test/own.png']));
    expect(await reopened.findImage('https://a.test/orphan.png')).toBeNull();
  });

  it('adds an owner by writing only the summary', async () => {
    await library.putImage(image('https://a.test/shared.png', 3), [1]);
    const imageReads = countValueReads('images');

    await library.addImageOwner('https://a.test/shared.png', 2);
    await library.addImageOwner('https://a.test/shared.png', 2);

    expect(imageReads()).toBe(0);
    expect(await library.findImageSummary('https://a.test/shared.png')).toEqual({
      url: 'https://a.test/shared.png',
      size: 3,
      entryIds: [1, 2],
    });
  });

  it('adds no owner to an image that is gone', async () => {
    await library.addImageOwner('https://a.test/gone.png', 2);
    expect(await library.findImageSummary('https://a.test/gone.png')).toBeNull();
    expect(library.imageUrls().size).toBe(0);
  });

  it('upgrades a v1 library: keeps the text, drops the images', async () => {
    await writeV1Library();
    TestBed.resetTestingModule();
    const upgraded = TestBed.inject(OfflineLibrary);

    expect(await upgraded.listItems()).toEqual([item(1)]);
    expect(await upgraded.findBody(1)).not.toBeNull();
    expect(await upgraded.findOwner()).toBe(7);
    expect(upgraded.imageUrls().size).toBe(0);
    expect(upgraded.stats().imageBytes).toBe(0);
  });

  it("marks a compressed image's summary", async () => {
    await library.putImage({ ...image('https://a.test/copy.png'), compressed: true }, [1]);
    await library.putImage(image('https://a.test/original.png'), [1]);

    expect(library.compressedImageUrls()).toEqual(new Set(['https://a.test/copy.png']));
    expect((await library.findImageSummary('https://a.test/copy.png'))?.compressed).toBe(true);
    expect(await library.findImageSummary('https://a.test/original.png')).not.toHaveProperty(
      'compressed',
    );
    expect(await library.findImage('https://a.test/copy.png')).not.toHaveProperty('compressed');
  });

  it("keeps a compressed image's mark across a reload", async () => {
    await library.putItem(item(1));
    await library.putImage({ ...image('https://a.test/copy.png'), compressed: true }, [1]);
    TestBed.resetTestingModule();
    const reopened = TestBed.inject(OfflineLibrary);

    await reopened.reload();

    expect(reopened.compressedImageUrls()).toEqual(new Set(['https://a.test/copy.png']));
  });

  it('keeps its image url set while the urls stay the same', async () => {
    await library.putImage(image('https://a.test/1.png'), [1]);
    const urls = library.imageUrls();

    await library.putItem(item(1));
    await library.putItem(item(2));

    expect(library.imageUrls()).toBe(urls);
    expect(library.stats().items).toBe(2);
  });

  describe('shared with another tab', () => {
    let otherTab: OfflineLibrary;

    beforeEach(() => {
      otherTab = new OfflineLibrary();
    });

    it('learns what the other tab stored once it reloads', async () => {
      await library.ensureOpen();
      await otherTab.putItem(item(1));
      await otherTab.putImage(image('https://a.test/1.png'), [1]);
      expect(await library.isStored(1)).toBe(false);

      await library.reload();

      expect(await library.isStored(1)).toBe(true);
      expect(library.imageUrls()).toEqual(new Set(['https://a.test/1.png']));
    });

    it('drops on load an image whose owners are all gone, and keeps one an item still owns', async () => {
      await otherTab.putItem(item(1));
      await otherTab.putImage(image('https://a.test/orphan.png', 7), [5]);
      await otherTab.putImage(image('https://a.test/shared.png', 3), [1, 5]);
      await otherTab.putImage(image('https://a.test/own.png', 2), [1]);

      await library.ensureOpen();

      expect(await library.findImage('https://a.test/orphan.png')).toBeNull();
      expect([...library.imageUrls()]).toEqual([
        'https://a.test/own.png',
        'https://a.test/shared.png',
      ]);
      expect(library.stats()).toEqual({ items: 1, itemsWithImages: 1, imageBytes: 5 });
    });
  });

  it('runs concurrent claims for one account as one claim', async () => {
    await library.claimFor(7);
    const wipe = jest.spyOn(library, 'wipe');

    await Promise.all([library.claimFor(8), library.claimFor(8)]);

    expect(wipe).toHaveBeenCalledTimes(1);
    expect(await library.findOwner()).toBe(8);
  });

  describe('link articles', () => {
    it('stores and finds a link article', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1]));

      expect(await library.findLinkArticle('https://l.test/a')).toEqual(
        linkArticle('https://l.test/a', [1]),
      );
      expect(await library.findLinkArticle('https://l.test/missing')).toBeNull();
    });

    it('merges owners when a second entry stores the same url', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1]));
      await library.putLinkArticle(linkArticle('https://l.test/a', [2, 1]));

      expect((await library.findLinkArticle('https://l.test/a'))?.entryIds).toEqual([1, 2]);
    });

    it('adds owners in one call, once each', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1]));

      await library.addLinkArticleOwners('https://l.test/a', [2, 3, 2, 1]);
      await library.addLinkArticleOwners('https://l.test/gone', [2]);

      expect((await library.findLinkArticle('https://l.test/a'))?.entryIds).toEqual([1, 2, 3]);
      expect(await library.findLinkArticle('https://l.test/gone')).toBeNull();
    });

    it('replaces the content and reader version of a stored link article, keeping its owners', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1, 2]));
      const fresh = aReaderArticle({ url: 'https://l.test/a', title: 'fresh' });

      await library.replaceLinkArticleContent('https://l.test/a', {
        content: fresh,
        readerVersion: 'v2',
      });

      expect(await library.findLinkArticle('https://l.test/a')).toEqual({
        url: 'https://l.test/a',
        content: fresh,
        readerVersion: 'v2',
        entryIds: [1, 2],
      });
    });

    it('replaces no content where no link article is stored', async () => {
      await library.replaceLinkArticleContent('https://l.test/none', {
        content: ARTICLE,
        readerVersion: 'v2',
      });

      expect(await library.findLinkArticle('https://l.test/none')).toBeNull();
    });

    it('removing one owner keeps a shared link article', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1, 2]));

      await library.removeEntry(1);

      expect((await library.findLinkArticle('https://l.test/a'))?.entryIds).toEqual([2]);
    });

    it('removing the last owner deletes it', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1]));
      await library.putLinkArticle(linkArticle('https://l.test/b', [2]));

      await library.removeEntry(1);

      expect(await library.findLinkArticle('https://l.test/a')).toBeNull();
      expect(await library.findLinkArticle('https://l.test/b')).not.toBeNull();
    });

    it('removes an entry without reading the link articles of other entries', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1]));
      await library.putLinkArticle(linkArticle('https://l.test/b', [2]));
      const storeReads = countValueReads('linkArticles');

      await library.removeEntry(1);

      expect(storeReads()).toBe(0);
      expect(await library.findLinkArticle('https://l.test/b')).not.toBeNull();
    });

    it('drops on open a link article no stored item owns, and keeps one an item still owns beside a stale owner', async () => {
      await library.putItem(item(1));
      await library.putLinkArticle(linkArticle('https://l.test/orphan', [5]));
      await library.putLinkArticle(linkArticle('https://l.test/shared', [1, 5]));
      TestBed.resetTestingModule();

      const reopened = TestBed.inject(OfflineLibrary);
      await reopened.ensureOpen();

      expect(await reopened.findLinkArticle('https://l.test/orphan')).toBeNull();
      expect((await reopened.findLinkArticle('https://l.test/shared'))?.entryIds).toEqual([1, 5]);
    });

    it('drops on open a link article with no owner at all', async () => {
      await library.putItem(item(1));
      await library.putLinkArticle(linkArticle('https://l.test/unowned', []));
      TestBed.resetTestingModule();

      const reopened = TestBed.inject(OfflineLibrary);
      await reopened.ensureOpen();

      expect(await reopened.findLinkArticle('https://l.test/unowned')).toBeNull();
    });

    it('wipe clears link articles', async () => {
      await library.putLinkArticle(linkArticle('https://l.test/a', [1]));

      await library.wipe();

      expect(await library.findLinkArticle('https://l.test/a')).toBeNull();
    });

    it('upgrades a version 2 database and keeps its stores', async () => {
      await writeV2Library();
      TestBed.resetTestingModule();
      const upgraded = TestBed.inject(OfflineLibrary);

      expect(await upgraded.listItems()).toEqual([item(1)]);
      await upgraded.putLinkArticle(linkArticle('https://l.test/a', [1]));
      expect(await upgraded.findLinkArticle('https://l.test/a')).not.toBeNull();
    });
  });
});
