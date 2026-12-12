import { useFreshIndexedDatabase } from '../../../testing/fake-indexeddb-testing';
import { HttpStatusCode, provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { anEntry } from '../../../testing/entry-testing';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineItem } from '../library/offline-records';
import { OfflineSettings } from '../offline-settings.service';
import { DownloadPass } from '../sync/download-pass';
import { SyncProgress, SyncProgressView } from '../sync/sync-progress.service';
import { ImageBytes, ImageCompressor } from './image-compressor.service';
import { ImageDownload } from './image-download.service';
import { OfflineImagesSetting } from './offline-images-setting.service';
import { FIRST_WAIT_MS, LONGEST_WAIT_MS } from '../sync/fetch-backoff.service';
import { shiftNow } from '../../../testing/clock-testing';
import { takeFirstRequest } from '../../../testing/http-request-testing';
import { IMAGE_WORKERS } from '../sync/run-concurrently';

const realSetTimeout = globalThis.setTimeout;
const CAP = 10;

interface Server {
  sizes?: Record<string, number>;
  failing?: readonly string[];
  statuses?: Record<string, number>;
  tooManyOnce?: readonly string[];
  onFetch?: (url: string) => void;
}

function item(entryId: number, enteredAt: number, imageUrl: string | null): OfflineItem {
  return { entryId, entry: anEntry({ id: entryId, imageUrl }), enteredAt };
}

function failureStatus(source: string, server: Server): number | null {
  if (server.failing?.includes(source)) return HttpStatusCode.BadGateway;
  return server.statuses?.[source] ?? null;
}

function url(name: string): string {
  return `https://img.test/${name}.jpg`;
}

describe('ImageDownload', () => {
  useFreshIndexedDatabase();

  let http: HttpTestingController;
  let library: OfflineLibrary;
  let setting: OfflineImagesSetting;
  let download: ImageDownload;
  let fetched: string[];
  let interrupted: boolean;
  let unwanted: Set<number>;
  let pass: DownloadPass;
  let capBytes: WritableSignal<number>;
  let compressImages: WritableSignal<boolean>;
  let compress: jest.Mock<Promise<ImageBytes | null>, [ImageBytes]>;
  let progress: SyncProgress;
  let tooManyAnswered: Set<string>;

  beforeEach(() => {
    localStorage.clear();
    fetched = [];
    tooManyAnswered = new Set();
    interrupted = false;
    unwanted = new Set();
    capBytes = signal(CAP);
    compressImages = signal(true);
    compress = jest.fn<Promise<ImageBytes | null>, [ImageBytes]>(() => Promise.resolve(null));
    pass = {
      isInterrupted: () => interrupted,
      isStillWanted: (entryId) => !unwanted.has(entryId),
      waitUntil: (time) => progress.waitUntil(time),
    };
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideAccountIdentity(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: OfflineSettings, useValue: { imageCapBytes: capBytes, compressImages } },
        { provide: ImageCompressor, useValue: { compress } },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    library = TestBed.inject(OfflineLibrary);
    setting = TestBed.inject(OfflineImagesSetting);
    download = TestBed.inject(ImageDownload);
    progress = TestBed.inject(SyncProgress);
    setting.setEnabled(true);
  });

  afterEach(() => http.verify());

  function macrotask(): Promise<void> {
    return new Promise((resolve) => realSetTimeout(resolve, 0));
  }

  async function store(items: readonly OfflineItem[]): Promise<void> {
    for (const stored of items) await library.putItem(stored);
  }

  function respond(request: TestRequest, server: Server): void {
    const source = request.request.params.get('url') ?? '';
    expect(request.request.url).toBe('/api/image-proxy');
    fetched.push(source);
    server.onFetch?.(source);
    if (server.tooManyOnce?.includes(source) && !tooManyAnswered.has(source)) {
      tooManyAnswered.add(source);
      request.flush(new ArrayBuffer(0), {
        status: HttpStatusCode.TooManyRequests,
        statusText: 'Too Many Requests',
        headers: { 'Retry-After': '2' },
      });
      return;
    }
    const status = failureStatus(source, server);
    if (status === 0) {
      request.error(new ProgressEvent('error'));
      return;
    }
    if (status !== null) {
      request.flush(new ArrayBuffer(0), { status, statusText: 'Failed' });
      return;
    }
    request.flush(new ArrayBuffer(server.sizes?.[source] ?? 2), {
      headers: { 'Content-Type': 'image/webp' },
    });
  }

  /** Answers one request a tick, in the order they were sent, like a server that is never instant. */
  async function run(items: readonly OfflineItem[], server: Server = {}): Promise<void> {
    let done = false;
    void download.run([...items], pass).then(() => (done = true));
    for (let attempt = 0; attempt < 2000 && !done; attempt++) {
      const first = takeFirstRequest(http);
      if (first) respond(first, server);
      await macrotask();
    }
    expect(done).toBe(true);
  }

  /** Answers every request in flight at once; resolves to the most that were ever in flight together. */
  async function runAnsweringAllAtOnce(
    items: readonly OfflineItem[],
    server: Server = {},
  ): Promise<number> {
    let done = false;
    let mostInFlight = 0;
    void download.run([...items], pass).then(() => (done = true));
    for (let attempt = 0; attempt < 500 && !done; attempt++) {
      const pending = http.match(() => true);
      mostInFlight = Math.max(mostInFlight, pending.length);
      for (const request of pending) respond(request, server);
      await macrotask();
    }
    expect(done).toBe(true);
    return mostInFlight;
  }

  function manyItems(count: number): OfflineItem[] {
    return Array.from({ length: count }, (_, index) =>
      item(index + 1, count - index, url(`image-${index + 1}`)),
    );
  }

  it('fetches up to six images at once', async () => {
    const items = manyItems(9);
    await store(items);
    capBytes.set(100);

    expect(await runAnsweringAllAtOnce(items)).toBe(IMAGE_WORKERS);
    expect(library.imageUrls().size).toBe(9);
  });

  it('never passes the cap with images fetched at once, keeping the newest', async () => {
    const items = manyItems(6);
    await store(items);
    const sizes = Object.fromEntries(items.map(({ entry }) => [entry.imageUrl ?? '', 3]));
    const storedAfterEachPut: number[] = [];
    const putImage = library.putImage.bind(library);
    jest.spyOn(library, 'putImage').mockImplementation(async (image, entryIds) => {
      await putImage(image, entryIds);
      storedAfterEachPut.push(library.stats().imageBytes);
    });

    await runAnsweringAllAtOnce(items, { sizes });

    expect(Math.max(...storedAfterEachPut)).toBeLessThanOrEqual(CAP);
    expect(library.imageUrls()).toEqual(new Set([url('image-1'), url('image-2'), url('image-3')]));
  });

  it('counts every fetch once on the progress, up to its total, with images fetched at once', async () => {
    const items = manyItems(9);
    await store(items);
    capBytes.set(100);
    const counts: number[] = [];
    const stepDone = progress.stepDone.bind(progress);
    jest.spyOn(progress, 'stepDone').mockImplementation(() => {
      stepDone();
      counts.push(progress.view()?.done ?? -1);
    });

    await runAnsweringAllAtOnce(items, { failing: [url('image-4')] });

    expect(counts).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9]);
    expect(progress.view()).toEqual(
      expect.objectContaining({ phase: 'images', total: 9, done: 9 }),
    );
  });

  it('does nothing while switched off, not even evicting over the cap', async () => {
    const items = [item(1, 1, url('new'))];
    await store(items);
    await library.putImage(
      { url: url('old'), bytes: new ArrayBuffer(CAP + 1), type: 'image/png' },
      [1],
    );
    setting.setEnabled(false);

    await run(items);

    expect(fetched).toEqual([]);
    expect(await library.findImageSummary(url('old'))).not.toBeNull();
  });

  it('asks the image proxy for the offline budget', async () => {
    const items = [item(1, 1, url('a'))];
    await store(items);
    const params: (string | null)[] = [];
    void download.run([...items], pass);
    for (let attempt = 0; attempt < 100 && params.length === 0; attempt++) {
      for (const request of http.match(() => true)) {
        params.push(request.request.params.get('for'));
        respond(request, {});
      }
      await macrotask();
    }

    expect(params).toEqual(['offline']);
  });

  it('fetches nothing with the cache size None', async () => {
    const items = [item(1, 1, url('a'))];
    await store(items);
    capBytes.set(0);
    const startPhase = jest.spyOn(progress, 'startPhase');

    await run(items);

    expect(fetched).toEqual([]);
    expect(startPhase).not.toHaveBeenCalled();
  });

  it('cleans out every stored image with the cache size None', async () => {
    const items = [item(1, 1, url('a'))];
    await store(items);
    await library.putImage({ url: url('a'), bytes: new ArrayBuffer(2), type: 'image/png' }, [1]);
    capBytes.set(0);

    await run(items);

    expect(fetched).toEqual([]);
    expect(library.imageUrls()).toEqual(new Set());
  });

  it('starts no images phase once the pass is interrupted', async () => {
    const items = [item(1, 1, url('a'))];
    await store(items);
    interrupted = true;
    const startPhase = jest.spyOn(progress, 'startPhase');

    await run(items);

    expect(startPhase).not.toHaveBeenCalled();
    expect(fetched).toEqual([]);
  });

  it('tries a URL shared by two items once a run, so done never passes total', async () => {
    const items = [item(1, 2, url('shared')), item(2, 1, url('shared'))];
    await store(items);

    await run(items, { failing: [url('shared')] });

    expect(fetched).toEqual([url('shared')]);
    expect(progress.view()).toEqual(expect.objectContaining({ done: 1, total: 1 }));
  });

  describe('countMissingNow', () => {
    const items = [item(1, 1, url('a')), item(2, 2, url('b')), item(3, 3, url('c'))];

    beforeEach(async () => {
      await store(items);
      await library.putImage({ url: url('b'), bytes: new ArrayBuffer(1), type: 'image/png' }, [2]);
    });

    it('counts the images not yet stored', async () => {
      expect(await download.countMissingNow(items)).toBe(2);
    });

    it('is zero while switched off', async () => {
      setting.setEnabled(false);

      expect(await download.countMissingNow(items)).toBe(0);
    });

    it('is zero with the cache size None', async () => {
      capBytes.set(0);

      expect(await download.countMissingNow(items)).toBe(0);
    });
  });

  it('shows the images phase with the missing count', async () => {
    const items = [item(1, 1, url('a')), item(2, 2, url('b')), item(3, 3, url('c'))];
    await store(items);
    await library.putImage({ url: url('b'), bytes: new ArrayBuffer(1), type: 'image/png' }, [2]);
    const viewsAtFetch: (SyncProgressView | null)[] = [];

    await run(items, { onFetch: () => viewsAtFetch.push(progress.view()) });

    expect(viewsAtFetch).toEqual([
      expect.objectContaining({ phase: 'images', total: 2, done: 0 }),
      expect.objectContaining({ phase: 'images', total: 2, done: 1 }),
    ]);
    expect(progress.view()).toEqual(expect.objectContaining({ total: 2, done: 2 }));
  });

  it('counts a failed fetch as done', async () => {
    const items = [item(1, 1, url('a')), item(2, 2, url('b'))];
    await store(items);

    await run(items, { failing: [url('b')] });

    expect(progress.view()).toEqual(expect.objectContaining({ phase: 'images', done: 2 }));
  });

  it('limits the remaining count by the room left', async () => {
    const megabyte = 1_000_000;
    const imageSize = 300_000;
    const names = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'];
    const items = names.map((name, index) => item(index + 1, names.length - index, url(name)));
    await store(items);
    capBytes.set(megabyte);
    const limitRemaining = jest.spyOn(progress, 'limitRemaining');
    const sizes = Object.fromEntries(names.map((name) => [url(name), imageSize]));

    await run(items, { sizes });

    expect(progress.view()?.total).toBe(10);
    expect(limitRemaining).toHaveBeenNthCalledWith(2, 1);
  });

  it('starts no fetch and stores nothing once the cache size turns None mid-run', async () => {
    const items = manyItems(9);
    await store(items);

    await run(items, { onFetch: () => capBytes.set(0) });

    expect(fetched).toHaveLength(IMAGE_WORKERS);
    expect(library.imageUrls().size).toBe(0);
  });

  describe('under a rate limit', () => {
    beforeEach(() => {
      jest.useFakeTimers({ doNotFake: ['setImmediate', 'queueMicrotask', 'nextTick'] });
    });

    afterEach(() => jest.useRealTimers());

    it('waits out a 429, then stores the image', async () => {
      const items = [item(1, 1, url('a'))];
      await store(items);
      let done = false;
      void download.run([...items], pass).then(() => (done = true));
      for (let attempt = 0; attempt < 100 && fetched.length === 0; attempt++) {
        for (const request of http.match(() => true)) {
          respond(request, { tooManyOnce: [url('a')] });
        }
        await macrotask();
      }
      for (let tick = 0; tick < 20; tick++) await macrotask();

      expect(progress.view()?.waitingUntil).toEqual(expect.any(Number));
      expect(http.match(() => true)).toEqual([]);
      await jest.advanceTimersByTimeAsync(2000);
      for (let attempt = 0; attempt < 100 && !done; attempt++) {
        for (const request of http.match(() => true)) respond(request, {});
        await macrotask();
      }

      expect(done).toBe(true);
      expect(fetched).toEqual([url('a'), url('a')]);
      expect(library.imageUrls()).toEqual(new Set([url('a')]));
    });
  });

  it('downloads the newest entered first, then the newest entry, through the image proxy', async () => {
    const older = item(1, 1, url('a'));
    const earlier = {
      ...item(2, 2, url('b')),
      entry: anEntry({ id: 2, imageUrl: url('b'), publishedAt: '2026-01-01T00:00:00Z' }),
    };
    const later = {
      ...item(3, 2, url('c')),
      entry: anEntry({ id: 3, imageUrl: url('c'), publishedAt: '2026-02-01T00:00:00Z' }),
    };
    await store([older, earlier, later]);

    await run([older, earlier, later], { sizes: { [url('c')]: 3 } });

    expect(fetched).toEqual([url('c'), url('b'), url('a')]);
    const stored = await library.findImage(url('c'));
    expect(stored).toEqual(expect.objectContaining({ type: 'image/webp' }));
    expect(stored?.bytes.byteLength).toBe(3);
    expect(await library.findImageSummary(url('c'))).toEqual({
      url: url('c'),
      size: 3,
      entryIds: [3],
    });
  });

  it('adds an entry to an image already stored, without fetching it again', async () => {
    await library.putImage(
      { url: url('shared'), bytes: new ArrayBuffer(2), type: 'image/png' },
      [5],
    );
    const items = [item(6, 2, url('shared')), item(7, 1, url('shared'))];
    await store(items);

    await run(items);

    expect(fetched).toEqual([]);
    expect((await library.findImageSummary(url('shared')))?.entryIds).toEqual([5, 6, 7]);
  });

  it('stops when the switch turns off mid-run and keeps what it stored', async () => {
    const items = [item(1, 3, url('a')), item(2, 2, url('b')), item(3, 1, url('c'))];
    await store(items);

    await run(items, { onFetch: (source) => source === url('b') && setting.setEnabled(false) });

    expect(fetched).toEqual([url('a'), url('b'), url('c')]);
    expect(await library.findImageSummary(url('a'))).not.toBeNull();
    expect(await library.findImageSummary(url('b'))).toBeNull();
  });

  it('stops when the pass is interrupted, and skips an entry no longer wanted', async () => {
    const items = [item(1, 3, url('a')), item(2, 2, url('b')), item(3, 1, url('c'))];
    await store(items);
    unwanted.add(1);

    await run(items, { onFetch: () => (interrupted = true) });

    expect(fetched).toEqual([url('b'), url('c')]);
    expect(library.imageUrls().size).toBe(0);
  });

  it('skips an image larger than the cap and stops at the first that would pass it', async () => {
    const items = [
      item(1, 4, url('huge')),
      item(2, 3, url('a')),
      item(3, 2, url('b')),
      item(4, 1, url('c')),
    ];
    await store(items);

    await run(items, { sizes: { [url('huge')]: CAP + 1, [url('a')]: 6, [url('b')]: 6 } });

    expect(fetched).toEqual([url('huge'), url('a'), url('b'), url('c')]);
    expect([...library.imageUrls()]).toEqual([url('a')]);
  });

  it('over the cap, drops the oldest items’ images but never their text or a shared image', async () => {
    const oldest = item(1, 1, url('old'));
    const newest = item(2, 2, url('new'));
    await store([oldest, newest]);
    const detail = { contentHtml: `<img src="${url('shared')}">`, chapters: [], transcript: null };
    await library.putBody({ entryId: 1, detail });
    await library.putBody({ entryId: 2, detail });
    await library.putImage({ url: url('old'), bytes: new ArrayBuffer(6), type: 'image/png' }, [1]);
    await library.putImage(
      { url: url('shared'), bytes: new ArrayBuffer(2), type: 'image/png' },
      [1, 2],
    );

    await run([oldest, newest], { sizes: { [url('new')]: 6 } });

    expect(fetched).toEqual([url('new')]);
    expect(library.imageUrls()).toEqual(new Set([url('new'), url('shared')]));
    expect(library.stats().imageBytes).toBe(8);
    expect(await library.findItem(1)).not.toBeNull();
    expect(await library.findBody(1)).not.toBeNull();
  });

  it('keeps the cap set when the run starts though a larger one is picked mid-run', async () => {
    const items = [item(1, 2, url('a')), item(2, 1, url('b'))];
    await store(items);

    await run(items, {
      sizes: { [url('a')]: 6, [url('b')]: 6 },
      onFetch: (source) => {
        if (source === url('a')) capBytes.set(100);
      },
    });

    expect(fetched).toEqual([url('a'), url('b')]);
    expect(library.imageUrls()).toEqual(new Set([url('a')]));
  });

  it('stops storing at a smaller cap picked mid-run', async () => {
    const items = [item(1, 2, url('a')), item(2, 1, url('b'))];
    await store(items);

    await run(items, {
      sizes: { [url('a')]: 3, [url('b')]: 3 },
      onFetch: (source) => {
        if (source === url('a')) capBytes.set(4);
      },
    });

    expect(library.imageUrls()).toEqual(new Set([url('a')]));
    expect(library.stats().imageBytes).toBeLessThanOrEqual(4);
  });

  async function storeImage(source: string, size: number, entryIds: number[]): Promise<void> {
    await library.putImage(
      { url: source, bytes: new ArrayBuffer(size), type: 'image/png' },
      entryIds,
    );
  }

  it('still evicts over the cap after an image stopped the downloads', async () => {
    const newest = item(1, 3, url('a'));
    const older = item(2, 2, url('b'));
    const oldest = item(3, 1, url('c'));
    await store([newest, older, oldest]);
    await storeImage(url('b'), 8, [2]);

    await run([newest, older, oldest], { sizes: { [url('a')]: 3, [url('c')]: 1 } });

    expect(fetched).toEqual([url('a'), url('c')]);
    expect(library.imageUrls()).toEqual(new Set([url('a')]));
    expect(library.stats().imageBytes).toBeLessThanOrEqual(CAP);
  });

  describe('drops nothing when the pass stops before the drop', () => {
    const items = [item(1, 3, url('first')), item(2, 2, url('second')), item(3, 1, url('third'))];

    beforeEach(async () => {
      await store(items);
      await storeImage(url('first'), 6, [1]);
      await storeImage(url('second'), 6, [2]);
      await storeImage(url('third'), 6, [3]);
    });

    async function evictWhile(meanwhile: () => void): Promise<void> {
      const listItems = library.listItems.bind(library);
      jest.spyOn(library, 'listItems').mockImplementation(async () => {
        const listed = await listItems();
        meanwhile();
        return listed;
      });
      await download.evictOverCap(CAP, pass);
    }

    it('when the switch turns off', async () => {
      await evictWhile(() => setting.setEnabled(false));

      expect(library.imageUrls()).toEqual(new Set([url('first'), url('second'), url('third')]));
    });

    it('when another account signs in', async () => {
      await evictWhile(() => (interrupted = true));

      expect(library.imageUrls()).toEqual(new Set([url('first'), url('second'), url('third')]));
    });
  });

  describe('evictOverCap', () => {
    const items = [item(1, 3, url('a')), item(2, 2, url('b1')), item(3, 1, url('c'))];

    beforeEach(async () => {
      await store(items);
      await storeImage(url('a'), 4, [1]);
      await storeImage(url('b1'), 3, [2]);
      await storeImage(url('b2'), 3, [2]);
      await storeImage(url('c'), 4, [3]);
    });

    it('removes oldest items first, a whole item at a time, in one call', async () => {
      const removeImages = jest.spyOn(library, 'removeImages');

      await download.evictOverCap(CAP, pass);

      expect(removeImages).toHaveBeenCalledTimes(1);
      expect(removeImages).toHaveBeenCalledWith([url('c')]);
      expect(library.imageUrls()).toEqual(new Set([url('a'), url('b1'), url('b2')]));
    });

    it('drops every image of a rank together, though one would suffice', async () => {
      const removeImages = jest.spyOn(library, 'removeImages');

      await download.evictOverCap(7, pass);

      expect(removeImages).toHaveBeenCalledTimes(1);
      expect(new Set(removeImages.mock.calls[0][0])).toEqual(
        new Set([url('c'), url('b1'), url('b2')]),
      );
      expect(library.imageUrls()).toEqual(new Set([url('a')]));
    });

    it('evicts down to a smaller cap outside a download run, without a request', async () => {
      await download.evictOverCap(4, pass);

      expect(library.imageUrls()).toEqual(new Set([url('a')]));
      expect(fetched).toEqual([]);
    });
  });

  it('ranks every stored item, not only the items of the run', async () => {
    const oldest = item(1, 1, url('old'));
    const newer = item(2, 2, url('new'));
    await store([oldest, newer]);
    await storeImage(url('old'), 6, [1]);
    await storeImage(url('new'), 6, [2]);

    await run([newer]);

    expect(library.imageUrls()).toEqual(new Set([url('new')]));
    expect(fetched).toEqual([]);
  });

  it('never evicts an image one of whose owners is not stored', async () => {
    await store([item(3, 1, url('c'))]);
    await storeImage(url('x'), 6, [3, 99]);

    await download.evictOverCap(0, pass);

    expect(library.imageUrls()).toEqual(new Set([url('x')]));
  });

  describe('after a failed fetch', () => {
    const items = [item(1, 2, url('a')), item(2, 1, url('b'))];

    beforeEach(() => store(items));

    afterEach(() => jest.restoreAllMocks());

    it('waits before asking for the image again, then stores it', async () => {
      await run(items, { failing: [url('a')] });
      await run(items);
      expect(fetched).toEqual([url('a'), url('b')]);
      expect(await download.countMissingNow(items)).toBe(0);

      shiftNow(FIRST_WAIT_MS);
      await run(items);

      expect(fetched).toEqual([url('a'), url('b'), url('a')]);
      expect(library.imageUrls()).toEqual(new Set([url('a'), url('b')]));
    });

    it('waits a week for an image the proxy has none of', async () => {
      await run(items, { statuses: { [url('a')]: HttpStatusCode.NotFound } });
      shiftNow(LONGEST_WAIT_MS - 60_000);
      await run(items);

      expect(fetched).toEqual([url('a'), url('b')]);
    });

    it('asks again next run after a lost connection', async () => {
      await run(items, { statuses: { [url('a')]: 0 } });
      await run(items);

      expect(fetched).toEqual([url('a'), url('b'), url('a')]);
    });
  });

  describe('compressing', () => {
    function smaller(size: number): (image: ImageBytes) => Promise<ImageBytes> {
      return () => Promise.resolve({ bytes: new ArrayBuffer(size), type: 'image/jpeg' });
    }

    it('stores the compressed copy with the option on', async () => {
      const items = [item(1, 1, url('a'))];
      await store(items);
      compress.mockImplementation(smaller(1));

      await run(items, { sizes: { [url('a')]: 4 } });

      expect(compress).toHaveBeenCalledWith({ bytes: expect.any(ArrayBuffer), type: 'image/webp' });
      const stored = await library.findImage(url('a'));
      expect(stored?.bytes.byteLength).toBe(1);
      expect(stored?.type).toBe('image/jpeg');
      expect(await library.findImageSummary(url('a'))).toEqual({
        url: url('a'),
        size: 1,
        entryIds: [1],
        compressed: true,
      });
    });

    it('stores the original with the option off', async () => {
      const items = [item(1, 1, url('a'))];
      await store(items);
      compressImages.set(false);
      compress.mockImplementation(smaller(1));

      await run(items, { sizes: { [url('a')]: 4 } });

      expect(compress).not.toHaveBeenCalled();
      expect((await library.findImage(url('a')))?.bytes.byteLength).toBe(4);
      expect(await library.findImageSummary(url('a'))).not.toHaveProperty('compressed');
    });

    it('stores the original when the compressor keeps it', async () => {
      const items = [item(1, 1, url('a'))];
      await store(items);

      await run(items, { sizes: { [url('a')]: 4 } });

      expect(compress).toHaveBeenCalledTimes(1);
      expect((await library.findImage(url('a')))?.type).toBe('image/webp');
      expect(await library.findImageSummary(url('a'))).toEqual({
        url: url('a'),
        size: 4,
        entryIds: [1],
      });
    });

    it('stores the original when the compressor fails', async () => {
      const items = [item(1, 1, url('a'))];
      await store(items);
      compress.mockRejectedValue(new Error('encode failed'));

      await run(items, { sizes: { [url('a')]: 4 } });

      expect((await library.findImage(url('a')))?.bytes.byteLength).toBe(4);
      expect(await library.findImageSummary(url('a'))).not.toHaveProperty('compressed');
    });

    it('counts the compressed size against the cap', async () => {
      const items = [item(1, 2, url('a')), item(2, 1, url('b'))];
      await store(items);
      compress.mockImplementation(smaller(4));

      await run(items, { sizes: { [url('a')]: 8, [url('b')]: 8 } });

      expect(library.imageUrls()).toEqual(new Set([url('a'), url('b')]));
      expect(library.stats().imageBytes).toBe(8);
    });

    it('stores nothing when the pass is interrupted while compressing', async () => {
      const items = [item(1, 1, url('a'))];
      await store(items);
      compress.mockImplementation((image) => {
        interrupted = true;
        return smaller(1)(image);
      });

      await run(items, { sizes: { [url('a')]: 4 } });

      expect(library.imageUrls()).toEqual(new Set());
    });

    it('stores originals once the option turns off mid-pass', async () => {
      const items = [item(1, 2, url('a')), item(2, 1, url('b'))];
      await store(items);
      compress.mockImplementation((image) => {
        compressImages.set(false);
        return smaller(1)(image);
      });

      await run(items, { sizes: { [url('a')]: 4, [url('b')]: 4 } });

      expect(compress).toHaveBeenCalledTimes(1);
      expect(library.compressedImageUrls()).toEqual(new Set([url('a')]));
      expect((await library.findImage(url('b')))?.bytes.byteLength).toBe(4);
    });
  });
});
