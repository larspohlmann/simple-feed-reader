import { useFreshIndexedDatabase } from '../../../testing/fake-indexeddb-testing';
import { HttpStatusCode, provideHttpClient, withInterceptors } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { WritableSignal, computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { AccountIdentity } from '../../core/auth/account-identity';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { EntryRowCache, KeptChange } from '../../reader/state/entry-row-cache';
import { connectivityInterceptor } from '../connectivity.interceptor';
import { ConnectivityService, OFFLINE_AFTER_MS } from '../connectivity.service';
import { ImageDownload } from '../images/image-download.service';
import { OfflineImagesSetting } from '../images/offline-images-setting.service';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineMode } from '../offline-settings.service';
import { OfflineSync } from './offline-sync.service';
import { PACE_WINDOW_MS, READER_PER_WINDOW } from './paced-queue';
import { takeFirstRequest } from '../../../testing/http-request-testing';
import { ARTICLE_WORKERS } from './run-concurrently';
import { SyncProgress, SyncProgressView } from './sync-progress.service';

const realSetTimeout = globalThis.setTimeout;

interface KeptRow {
  id: number;
  url: string | null;
  titleDerived: boolean;
}

interface SeenRequest {
  line: string;
  view: SyncProgressView | null;
}

interface ServerOptions {
  failingExtractions?: readonly number[];
  failingPage?: number;
  statelessIds?: readonly number[];
}

const PAGE_LENGTH = 2;
const MEGABYTE = 1024 * 1024;

function article(id: number): KeptRow {
  return { id, url: `https://site.test/${id}`, titleDerived: false };
}

function labelOf(id: number): { id: number; name: string; color: null; icon: null } {
  return { id: id * 100, name: `label ${id}`, color: null, icon: null };
}

function installLocks(request: (...lockArguments: never[]) => unknown): void {
  Object.defineProperty(navigator, 'locks', { value: { request }, configurable: true });
}

function removeLocks(): void {
  delete (navigator as { locks?: unknown }).locks;
}

function savedSummary(id: number) {
  return {
    text: `Summary ${id}.`,
    source: 'reader' as const,
    model: 'Mistral Small',
    createdAt: '2026-12-12T10:00:00Z',
  };
}

describe('OfflineSync', () => {
  useFreshIndexedDatabase();

  let http: HttpTestingController;
  let library: OfflineLibrary;
  let sync: OfflineSync;
  let unreachable: WritableSignal<boolean>;
  let serverAnswers: boolean;
  let mode: WritableSignal<OfflineMode>;
  let userId: WritableSignal<number | null>;
  let keptChanges: Subject<KeptChange>;
  let requested: string[];
  let seen: SeenRequest[];
  let progress: SyncProgress;

  beforeEach(() => {
    localStorage.clear();
    unreachable = signal(false);
    serverAnswers = true;
    mode = signal<OfflineMode>('automatic');
    userId = signal<number | null>(1);
    keptChanges = new Subject<KeptChange>();
    requested = [];
    seen = [];
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        {
          provide: ConnectivityService,
          useValue: {
            unreachable: computed(() => mode() === 'on' || unreachable()),
            mode,
            confirmReachable: () => {
              if (mode() !== 'on' && serverAnswers) unreachable.set(false);
              return Promise.resolve(mode() !== 'on' && serverAnswers);
            },
          },
        },
        { provide: AccountIdentity, useValue: { userId } },
        { provide: EntryRowCache, useValue: { keptChanges } },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    library = TestBed.inject(OfflineLibrary);
    sync = TestBed.inject(OfflineSync);
    progress = TestBed.inject(SyncProgress);
  });

  afterEach(() => http.verify());

  function macrotask(): Promise<void> {
    return new Promise((resolve) => realSetTimeout(resolve, 0));
  }

  function record(request: TestRequest): void {
    const line = `${request.request.method} ${request.request.urlWithParams}`;
    requested.push(line);
    seen.push({ line, view: progress.view() });
  }

  async function nextRequest(): Promise<TestRequest> {
    for (let attempt = 0; attempt < 200; attempt++) {
      const request = takeFirstRequest(http);
      if (request) {
        record(request);
        return request;
      }
      await macrotask();
    }
    throw new Error('no request went out');
  }

  async function settle(): Promise<void> {
    for (let attempt = 0; attempt < 200 && sync.running(); attempt++) await macrotask();
    expect(sync.running()).toBe(false);
  }

  function answer(request: TestRequest, rows: readonly KeptRow[], options: ServerOptions): void {
    const { method, url } = request.request;
    if (method === 'GET' && url === '/api/entries') return answerPage(request, rows, options);
    if (method === 'POST' && url === '/api/entries/state') return answerStates(request, options);
    const reader = /^\/api\/entries\/(\d+)\/reader$/.exec(url);
    if (reader) return answerExtraction(request, Number(reader[1]), options);
    const detail = /^\/api\/entries\/(\d+)$/.exec(url);
    if (detail) return answerDetail(request, Number(detail[1]));
    if (method === 'GET' && url === '/api/image-proxy') {
      return request.flush(new ArrayBuffer(2), { headers: { 'Content-Type': 'image/png' } });
    }
    throw new Error(`unexpected request ${method} ${url}`);
  }

  function answerPage(
    request: TestRequest,
    rows: readonly KeptRow[],
    options: ServerOptions,
  ): void {
    const page = Number(request.request.params.get('cursor') ?? '0');
    if (page === options.failingPage) {
      request.flush('', { status: 502, statusText: 'Bad Gateway' });
      return;
    }
    const start = page * PAGE_LENGTH;
    const more = start + PAGE_LENGTH < rows.length;
    request.flush({
      entries: rows
        .slice(start, start + PAGE_LENGTH)
        .map((row) => ({ linkCards: [], thread: [], ...row })),
      nextCursor: more ? String(page + 1) : null,
    });
  }

  function answerStates(request: TestRequest, options: ServerOptions): void {
    const { ids } = request.request.body as { ids: number[] };
    const stated = ids.filter((id) => !options.statelessIds?.includes(id));
    request.flush({
      states: stated.map((id) => ({ id, isKept: true, isFavorite: false, labels: [labelOf(id)] })),
    });
  }

  function answerExtraction(request: TestRequest, id: number, options: ServerOptions): void {
    if (options.failingExtractions?.includes(id)) {
      request.flush({ status: 'failed', url: null, reason: 'fetch', detail: null });
      return;
    }
    request.flush({ status: 'ok', url: `https://site.test/${id}`, contentHtml: `<p>a${id}</p>` });
  }

  function answerDetail(request: TestRequest, id: number): void {
    request.flush({
      entry: { id, contentHtml: `<p>b${id}</p>`, chapters: [], transcript: null },
      completed: {},
      aiSummary: savedSummary(id),
    });
  }

  /** Answers one request a tick, in the order they were sent, like a server that is never instant. */
  async function serve(rows: readonly KeptRow[], options: ServerOptions = {}): Promise<void> {
    for (let attempt = 0; attempt < 2000 && sync.running(); attempt++) {
      const request = takeFirstRequest(http);
      if (request) {
        record(request);
        answer(request, rows, options);
      }
      await macrotask();
    }
    await settle();
  }

  async function runPass(rows: readonly KeptRow[], options: ServerOptions = {}): Promise<void> {
    sync.requestPass();
    await serve(rows, options);
  }

  /** Answers the pass's requests until one whose url matches `isTarget`, which is answered after `meanwhile`. */
  async function answerUntil(
    rows: readonly KeptRow[],
    isTarget: (url: string) => boolean,
    meanwhile: () => void,
  ): Promise<void> {
    for (let attempt = 0; attempt < 50; attempt++) {
      const request = await nextRequest();
      const hit = isTarget(request.request.url);
      if (hit) meanwhile();
      answer(request, rows, {});
      if (hit) return;
    }
    throw new Error('the awaited request never went out');
  }

  function keptListRequests(): string[] {
    return requested.filter((line) => line.startsWith('GET /api/entries?'));
  }

  function extractions(): string[] {
    return requested.filter((line) => line.includes('/reader'));
  }

  function textRequests(): string[] {
    return requested.filter((line) => /^GET \/api\/entries\/\d+$/.test(line));
  }

  function moreArticlesThanWorkers(): KeptRow[] {
    return Array.from({ length: ARTICLE_WORKERS + 2 }, (_, index) => article(index + 1));
  }

  it('pages until the cursor ends and stores each item with the state its labels come from', async () => {
    await runPass([article(1), article(2), article(3)]);

    expect(requested.filter((line) => line.startsWith('GET /api/entries?'))).toEqual([
      'GET /api/entries?limit=100&view=kept',
      'GET /api/entries?limit=100&cursor=1&view=kept',
    ]);
    const stored = await library.findItem(3);
    expect(stored?.entry).toEqual(
      expect.objectContaining({ id: 3, isKept: true, stateLoaded: true, labels: [labelOf(3)] }),
    );
    expect(stored?.enteredAt).toEqual(expect.any(Number));
  });

  it('keeps the time an item first entered the library', async () => {
    await library.claimFor(1);
    await library.putItem({ entryId: 1, entry: article(1) as never, enteredAt: 5 });

    await runPass([article(1)]);

    expect((await library.findItem(1))?.enteredAt).toBe(5);
  });

  it('removes a stored entry that is no longer kept', async () => {
    await library.claimFor(1);
    await library.putItem({ entryId: 9, entry: article(9) as never, enteredAt: 5 });

    await runPass([article(1)]);

    expect(await library.findItem(9)).toBeNull();
    expect(await library.findItem(1)).not.toBeNull();
  });

  it('removes nothing when the list fails part-way', async () => {
    await library.claimFor(1);
    await library.putItem({ entryId: 9, entry: article(9) as never, enteredAt: 5 });

    await runPass([article(1), article(2), article(3)], { failingPage: 1 });

    expect(await library.findItem(9)).not.toBeNull();
  });

  it('walks no further and removes nothing once the server becomes unreachable during the kept list', async () => {
    const rows = [article(1), article(2), article(3)];
    await library.claimFor(1);
    await library.putItem({ entryId: 9, entry: article(9) as never, enteredAt: 5 });
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries',
      () => unreachable.set(true),
    );
    await serve(rows);

    expect(requested).toEqual(['GET /api/entries?limit=100&view=kept']);
    expect(await library.findItem(9)).not.toBeNull();
  });

  it('requests no state chunk once the mode turns on after the kept list', async () => {
    const rows = [article(1)];
    await library.claimFor(1);
    await library.putItem({ entryId: 9, entry: article(9) as never, enteredAt: 5 });
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries',
      () => mode.set('on'),
    );
    await serve(rows);

    expect(requested.filter((line) => line.startsWith('POST'))).toEqual([]);
    expect(await library.findItem(9)).not.toBeNull();
  });

  it('fetches a body for each item that has none', async () => {
    await library.claimFor(1);
    await library.putBody({
      entryId: 2,
      detail: { contentHtml: 'kept', chapters: [], transcript: null },
    });

    await runPass([article(1), article(2)]);

    expect(await library.findBody(1)).toEqual({
      entryId: 1,
      detail: { contentHtml: '<p>b1</p>', chapters: [], transcript: null },
      aiSummary: savedSummary(1),
    });
    expect(requested).not.toContain('GET /api/entries/2');
  });

  it('extracts articles, but not for a post or an entry without a URL', async () => {
    const post = { id: 2, url: 'https://social.test/2', titleDerived: true };
    const linkless = { id: 3, url: null, titleDerived: false };

    await runPass([article(1), post, linkless]);

    expect(extractions()).toEqual(['GET /api/entries/1/reader?for=offline']);
    expect((await library.findArticle(1))?.content).toEqual(
      expect.objectContaining({ status: 'ok', contentHtml: '<p>a1</p>' }),
    );
  });

  it('re-extracts an article made under another reader version, and not while the version is unknown', async () => {
    const version = TestBed.inject(ReaderOutputVersion);
    await runPass([article(1)]);
    expect(extractions()).toHaveLength(1);

    await runPass([article(1)]);
    expect(extractions()).toHaveLength(1);

    version.current.set('v2');
    await runPass([article(1)]);
    expect(extractions()).toHaveLength(2);
    expect((await library.findArticle(1))?.readerVersion).toBe('v2');

    await runPass([article(1)]);
    expect(extractions()).toHaveLength(2);

    version.current.set(null);
    await runPass([article(1)]);
    expect(extractions()).toHaveLength(2);
  });

  it('stores nothing for a failed extraction and tries again once the reader version changes', async () => {
    await runPass([article(1)], { failingExtractions: [1] });
    expect(await library.findArticle(1)).toBeNull();

    await runPass([article(1)]);
    expect(extractions()).toHaveLength(1);

    TestBed.inject(ReaderOutputVersion).current.set('v2');
    await runPass([article(1)]);
    expect(await library.findArticle(1)).not.toBeNull();
    expect(extractions()).toHaveLength(2);
  });

  it('tries an extraction that failed at the network level again next pass', async () => {
    sync.requestPass();
    await answerUntil(
      [article(1)],
      (url) => url === '/api/entries/1',
      () => undefined,
    );
    (await nextRequest()).error(new ProgressEvent('error'));
    await serve([article(1)]);
    expect(await library.findArticle(1)).toBeNull();

    await runPass([article(1)]);
    expect(await library.findArticle(1)).not.toBeNull();
  });

  it('sends no request at all while unreachable', async () => {
    unreachable.set(true);

    sync.start();
    sync.requestPass();
    await settle();

    expect(requested).toEqual([]);
  });

  it('an unkeep during a pass is not undone by it', async () => {
    sync.start();
    for (let attempt = 0; attempt < 10; attempt++) {
      const request = await nextRequest();
      const isBodyOfSeven = request.request.url === '/api/entries/7';
      if (isBodyOfSeven) keptChanges.next({ entryId: 7, isKept: false });
      answer(request, [article(7)], {});
      if (isBodyOfSeven) break;
    }
    await serve([article(7)]);

    expect(await library.findItem(7)).toBeNull();
    expect(await library.findBody(7)).toBeNull();
    expect(await library.findArticle(7)).toBeNull();
  });

  it('wipes the library when its owner differs before the pass writes', async () => {
    await library.claimFor(1);
    await library.putBody({
      entryId: 9,
      detail: { contentHtml: 'theirs', chapters: [], transcript: null },
    });
    userId.set(2);

    sync.requestPass();
    const list = await nextRequest();

    expect(await library.findOwner()).toBe(2);
    expect(await library.findBody(9)).toBeNull();
    answer(list, [], {});
    await serve([]);
  });

  it('claims the library for a new account at once, even while unreachable', async () => {
    await library.claimFor(1);
    await library.putBody({
      entryId: 9,
      detail: { contentHtml: 'theirs', chapters: [], transcript: null },
    });
    unreachable.set(true);
    sync.start();
    await settle();

    userId.set(2);
    TestBed.tick();
    for (let attempt = 0; attempt < 20; attempt++) await macrotask();

    expect(await library.findOwner()).toBe(2);
    expect(await library.findBody(9)).toBeNull();
    expect(requested).toEqual([]);
  });

  describe('across tabs', () => {
    const request = jest.fn();

    beforeEach(() => {
      request.mockReset();
      installLocks(request);
    });

    afterEach(removeLocks);

    it('skips the pass while another tab holds the sync lock', async () => {
      request.mockImplementation(
        (_name: string, options: LockOptions, callback?: LockGrantedCallback<unknown>) =>
          callback ? Promise.resolve(callback(null)) : new Promise(() => undefined),
      );

      sync.requestPass();
      await settle();

      expect(request).toHaveBeenCalledWith(
        'sfr-offline-sync',
        { ifAvailable: true },
        expect.any(Function),
      );
      expect(requested).toEqual([]);
    });

    it('after skipping, reloads the library once the other tab lets the lock go, queuing one reload at a time', async () => {
      const reload = jest.spyOn(library, 'reload').mockResolvedValue();
      const waiting: LockGrantedCallback<unknown>[] = [];
      request.mockImplementation(
        (
          _name: string,
          ...rest: [LockOptions, LockGrantedCallback<unknown>] | [LockGrantedCallback<unknown>]
        ) => {
          if (rest.length === 2) return Promise.resolve(rest[1](null));
          waiting.push(rest[0]);
          return new Promise(() => undefined);
        },
      );

      sync.requestPass();
      await settle();
      sync.requestPass();
      await settle();

      expect(waiting).toHaveLength(1);
      expect(reload).not.toHaveBeenCalled();
      await waiting[0]({ name: 'sfr-offline-sync', mode: 'exclusive' } as Lock);
      expect(reload).toHaveBeenCalledTimes(1);
    });

    it('runs the pass while it holds the sync lock', async () => {
      request.mockImplementation(
        (_name: string, _options: LockOptions, callback: LockGrantedCallback<unknown>) =>
          Promise.resolve(callback({ name: 'sfr-offline-sync', mode: 'exclusive' } as Lock)),
      );

      await runPass([article(1)]);

      expect(await library.findItem(1)).not.toBeNull();
    });
    it('shrinks under the sync lock after a reload', async () => {
      const calls: string[] = [];
      jest.spyOn(library, 'reload').mockImplementation(async () => void calls.push('reload'));
      const evict = jest
        .spyOn(TestBed.inject(ImageDownload), 'shrinkTo')
        .mockImplementation(async () => void calls.push('evict'));
      let release: () => Promise<unknown> = () => Promise.resolve();
      request.mockImplementation((_name: string, callback: LockGrantedCallback<unknown>) => {
        const held = new Promise((resolve) => {
          release = () =>
            Promise.resolve(callback({ name: 'sfr-offline-sync' } as Lock)).then(resolve);
        });
        return held;
      });

      const shrinking = sync.shrinkImagesTo(100 * MEGABYTE);
      await macrotask();

      expect(request).toHaveBeenCalledWith('sfr-offline-sync', expect.any(Function));
      expect(calls).toEqual([]);
      await release();
      await shrinking;
      expect(calls).toEqual(['reload', 'evict']);
      expect(evict).toHaveBeenCalledWith(100 * MEGABYTE);
    });
  });

  describe('a pass asked for while this tab shrinks the images', () => {
    let releaseShrink: (() => void) | null;
    let shrinking: Promise<void>;

    beforeEach(async () => {
      let pending = 0;
      const request = (
        _name: string,
        ...rest: [LockOptions, LockGrantedCallback<unknown>] | [LockGrantedCallback<unknown>]
      ): Promise<unknown> => {
        const callback = rest.length === 2 ? rest[1] : rest[0];
        if (rest.length === 2 && rest[0].ifAvailable && pending > 0) {
          return Promise.resolve(callback(null));
        }
        pending++;
        return Promise.resolve(callback({ name: 'sfr-offline-sync' } as Lock)).finally(
          () => pending--,
        );
      };
      installLocks(request);
      releaseShrink = null;
      jest
        .spyOn(TestBed.inject(ImageDownload), 'shrinkTo')
        .mockImplementation(() => new Promise((resolve) => (releaseShrink = resolve)));
      shrinking = sync.shrinkImagesTo(MEGABYTE);
      for (let attempt = 0; attempt < 200 && releaseShrink === null; attempt++) await macrotask();
    });

    afterEach(removeLocks);

    async function finishShrink(): Promise<void> {
      releaseShrink?.();
      await shrinking;
      await serve([article(1)]);
    }

    it('runs once the shrink lets the lock go', async () => {
      sync.requestPass();
      await settle();

      await finishShrink();

      expect(await library.findItem(1)).not.toBeNull();
    });

    it('runs a pass asked for by hand in off once the shrink lets the lock go', async () => {
      mode.set('off');
      await sync.syncNow();
      await settle();

      await finishShrink();

      expect(await library.findItem(1)).not.toBeNull();
    });

    it('drops an automatic pass asked for during the shrink once the mode switches to off', async () => {
      sync.requestPass();
      mode.set('off');
      await settle();

      await finishShrink();

      expect(requested).toEqual([]);
    });

    it('runs once the shrink lets the lock go when the mode returns to automatic', async () => {
      mode.set('off');
      sync.start();
      await settle();
      mode.set('automatic');
      TestBed.tick();
      await settle();

      await finishShrink();

      expect(await library.findItem(1)).not.toBeNull();
    });
  });

  it('shrinks even when downloading images is off', async () => {
    await library.claimFor(1);
    await library.putItem({ entryId: 1, entry: article(1) as never, enteredAt: 1 });
    await library.putImage(
      { url: 'https://img.test/1.png', bytes: new ArrayBuffer(6), type: 'image/png' },
      [1],
    );

    await sync.shrinkImagesTo(1);

    expect(library.imageUrls().size).toBe(0);
    expect(await library.findItem(1)).not.toBeNull();
  });

  it('runs no pass in on or off', async () => {
    for (const forced of ['on', 'off'] as const) {
      mode.set(forced);
      sync.requestPass();
      await settle();
    }

    expect(requested).toEqual([]);
  });

  it('requests a pass when the mode returns to automatic', async () => {
    mode.set('off');
    sync.start();
    await settle();
    expect(requested).toEqual([]);

    mode.set('automatic');
    TestBed.tick();
    await serve([article(1)]);

    expect(await library.findItem(1)).not.toBeNull();
  });

  it('stops a running pass when the mode turns on', async () => {
    const rows = moreArticlesThanWorkers();
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries/1',
      () => mode.set('on'),
    );
    await serve(rows);

    expect(textRequests()).toHaveLength(ARTICLE_WORKERS);
    expect(extractions()).toEqual([]);
  });

  it('stays interrupted once interrupted, though the cause heals at once', async () => {
    const rows = moreArticlesThanWorkers();
    const connectivity = TestBed.inject(ConnectivityService) as unknown as {
      unreachable: () => boolean;
    };
    let healOnRead = false;
    connectivity.unreachable = () => {
      const current = unreachable();
      if (healOnRead && current) unreachable.set(false);
      return current;
    };
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries/1',
      () => {
        unreachable.set(true);
        healOnRead = true;
      },
    );
    await serve(rows);

    expect(unreachable()).toBe(false);
    expect(textRequests()).toHaveLength(ARTICLE_WORKERS);
    expect(extractions()).toEqual([]);
    expect(sync.lastSyncAt()).toBeNull();
  });

  it('reloads the library at the start of every pass', async () => {
    const claims = jest.spyOn(library, 'claimFor');
    const reloads = jest.spyOn(library, 'reload');

    await runPass([]);
    await runPass([]);

    expect(reloads).toHaveBeenCalledTimes(2);
    expect(claims.mock.invocationCallOrder[1]).toBeLessThan(reloads.mock.invocationCallOrder[1]);
  });

  it('records the last sync only for a finished pass', async () => {
    const rows = [article(1), article(2)];
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries/1',
      () => mode.set('on'),
    );
    await serve(rows);
    mode.set('automatic');
    await runPass(rows, { failingPage: 0 });
    expect(sync.lastSyncAt()).toBeNull();

    const before = Date.now();
    await runPass(rows);

    expect(sync.lastSyncAt()).toBeGreaterThanOrEqual(before);
    expect(sync.lastSyncAt()).toBeLessThanOrEqual(Date.now());
  });

  it('still syncs on its own in automatic', async () => {
    sync.start();
    await serve([article(1)]);
    expect(await library.findItem(1)).not.toBeNull();

    keptChanges.next({ entryId: 2, isKept: true });
    await serve([article(1), article(2)]);
    expect(await library.findItem(2)).not.toBeNull();

    unreachable.set(true);
    TestBed.tick();
    unreachable.set(false);
    TestBed.tick();
    await serve([article(1), article(2), article(3)]);
    expect(await library.findItem(3)).not.toBeNull();
  });

  it('removes an unkept entry at once', async () => {
    await library.claimFor(1);
    await library.putItem({ entryId: 4, entry: article(4) as never, enteredAt: 5 });
    unreachable.set(true);
    sync.start();

    keptChanges.next({ entryId: 4, isKept: false });
    await macrotask();
    await macrotask();

    expect(await library.findItem(4)).toBeNull();
  });

  describe('by hand', () => {
    it('syncs by hand in off', async () => {
      mode.set('off');

      await sync.syncNow();
      await serve([article(1)]);

      expect(await library.findItem(1)).not.toBeNull();
      expect(sync.lastSyncAt()).not.toBeNull();
    });

    it('syncs by hand after a dropped request once the server answers', async () => {
      mode.set('off');
      unreachable.set(true);

      await sync.syncNow();
      await serve([article(1)]);

      expect(await library.findItem(1)).not.toBeNull();
    });

    it('does not sync by hand when the server does not answer', async () => {
      mode.set('off');
      unreachable.set(true);
      serverAnswers = false;

      await sync.syncNow();
      await settle();

      expect(sync.running()).toBe(false);
      expect(requested).toEqual([]);
    });

    it('syncs by hand in automatic', async () => {
      await sync.syncNow();
      await serve([article(1)]);

      expect(await library.findItem(1)).not.toBeNull();
    });

    it('does not sync by hand in on', async () => {
      mode.set('on');

      await sync.syncNow();
      expect(sync.running()).toBe(false);
      await settle();

      expect(requested).toEqual([]);
    });

    it('starts no pass on its own in off', async () => {
      mode.set('off');

      sync.start();
      keptChanges.next({ entryId: 2, isKept: true });
      unreachable.set(true);
      TestBed.tick();
      unreachable.set(false);
      TestBed.tick();
      sync.requestPass();
      for (let attempt = 0; attempt < 20; attempt++) await macrotask();

      expect(sync.running()).toBe(false);
      expect(requested).toEqual([]);
    });

    it('stops a manual pass in off when the server becomes unreachable', async () => {
      const rows = moreArticlesThanWorkers();
      mode.set('off');
      await sync.syncNow();
      await answerUntil(
        rows,
        (url) => url === '/api/entries/1',
        () => unreachable.set(true),
      );
      await serve(rows);

      expect(textRequests()).toHaveLength(ARTICLE_WORKERS);
      expect(extractions()).toEqual([]);
      expect(sync.lastSyncAt()).toBeNull();
    });

    it('keeps a running pass when automatic switches to off', async () => {
      const rows = [article(1), article(2), article(3)];
      sync.requestPass();
      await answerUntil(
        rows,
        (url) => url === '/api/entries/1',
        () => mode.set('off'),
      );
      await serve(rows);

      expect(requested).toContain('GET /api/entries/3');
      expect(extractions()).toHaveLength(3);
      expect(sync.lastSyncAt()).not.toBeNull();
    });

    it('drops a queued automatic pass once the mode switches to off', async () => {
      sync.start();
      await answerUntil(
        [article(1)],
        (url) => url === '/api/entries',
        () => {
          keptChanges.next({ entryId: 2, isKept: true });
          mode.set('off');
        },
      );
      await serve([article(1)]);

      expect(keptListRequests()).toHaveLength(1);
    });

    it('runs a pass asked for by hand in off while one is running', async () => {
      mode.set('off');
      await sync.syncNow();
      await answerUntil(
        [article(1)],
        (url) => url === '/api/entries',
        () => sync.syncNow(),
      );
      await serve([article(1)]);

      expect(keptListRequests()).toHaveLength(2);
    });

    it('removes an unkept copy in off', async () => {
      await library.claimFor(1);
      await library.putItem({ entryId: 4, entry: article(4) as never, enteredAt: 5 });
      mode.set('off');
      sync.start();

      keptChanges.next({ entryId: 4, isKept: false });
      await macrotask();
      await macrotask();

      expect(await library.findItem(4)).toBeNull();
    });
  });

  it('runs one pass at a time and one more for a request made during it', async () => {
    sync.requestPass();
    const firstList = await nextRequest();
    sync.requestPass();
    sync.requestPass();
    expect(http.match(() => true)).toEqual([]);
    answer(firstList, [], {});

    await serve([]);

    expect(keptListRequests()).toHaveLength(2);
  });

  it('skips a listed row the state answer leaves out, and keeps its stored copy', async () => {
    await library.claimFor(1);
    const storedCopy = { entryId: 2, entry: article(2) as never, enteredAt: 5 };
    await library.putItem(storedCopy);

    await runPass([article(1), article(2), article(3)], { statelessIds: [2, 3] });

    expect(await library.findItem(2)).toEqual(storedCopy);
    expect(await library.findItem(3)).toBeNull();
    expect(requested).not.toContain('GET /api/entries/3');
    expect(requested).not.toContain('GET /api/entries/3/reader?for=offline');
  });

  it('stops the body step when the account changes during it', async () => {
    const rows = moreArticlesThanWorkers();
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries/1',
      () => userId.set(2),
    );
    await serve(rows);

    expect(textRequests()).toHaveLength(ARTICLE_WORKERS);
    expect(extractions()).toEqual([]);
  });

  it('stops the article step when the account changes during it', async () => {
    const rows = moreArticlesThanWorkers();
    sync.requestPass();
    await answerUntil(
      rows,
      (url) => url === '/api/entries/1/reader',
      () => userId.set(2),
    );
    await serve(rows);

    expect(extractions()).toHaveLength(ARTICLE_WORKERS);
  });

  it('gives the items new to one pass one entry time, so the entry date orders them', async () => {
    let clock = 0;
    const now = jest.spyOn(Date, 'now').mockImplementation(() => ++clock);

    await runPass([article(1), article(2), article(3)]);
    now.mockRestore();

    const times = (await library.listItems()).map((stored) => stored.enteredAt);
    expect(new Set(times).size).toBe(1);
  });

  describe('progress', () => {
    function viewsAt(isTarget: (line: string) => boolean): (SyncProgressView | null)[] {
      return seen.filter(({ line }) => isTarget(line)).map(({ view }) => view);
    }

    async function storeBodies(ids: readonly number[]): Promise<void> {
      await library.claimFor(1);
      for (const entryId of ids) {
        await library.putBody({
          entryId,
          detail: { contentHtml: 'kept', chapters: [], transcript: null },
        });
      }
    }

    it('asks the reader for the offline budget', async () => {
      await runPass([article(1), article(2)]);

      expect(extractions()).toEqual([
        'GET /api/entries/1/reader?for=offline',
        'GET /api/entries/2/reader?for=offline',
      ]);
    });

    it('shows the texts phase while bodies load', async () => {
      await runPass([article(1), article(2), article(3)]);

      const views = viewsAt((line) => /^GET \/api\/entries\/\d+$/.test(line));
      expect(views[0]).toEqual(expect.objectContaining({ phase: 'texts', done: 0, total: 3 }));
      expect(views).toEqual(views.map(() => expect.objectContaining({ phase: 'texts', total: 3 })));
      const done = views.map((view) => view?.done ?? -1);
      expect(done).toEqual([...done].sort((left, right) => left - right));
    });

    it('counts in the articles phase only entries that ask the reader', async () => {
      const post = { id: 3, url: 'https://social.test/3', titleDerived: true };
      const linkless = { id: 4, url: null, titleDerived: false };

      await runPass([article(1), article(2), post, linkless]);

      expect(viewsAt((line) => line.includes('/reader'))[0]).toEqual(
        expect.objectContaining({ phase: 'articles', done: 0, total: 2 }),
      );
    });

    it('skips a phase with nothing to do', async () => {
      await storeBodies([1, 2]);

      await runPass([article(1), article(2)]);

      const shown = seen.map(({ view }) => view).filter((view) => view !== null);
      expect(shown[0]).toEqual(expect.objectContaining({ phase: 'articles' }));
    });

    it('starts no phase once the pass is interrupted before the downloads', async () => {
      const rows = [article(1), article(2)];
      const startPhase = jest.spyOn(progress, 'startPhase');
      sync.requestPass();
      await answerUntil(
        rows,
        (url) => url === '/api/entries/state',
        () => mode.set('on'),
      );
      await serve(rows);

      expect(startPhase).not.toHaveBeenCalled();
    });

    it('shows no progress after the pass', async () => {
      await runPass([article(1)]);

      expect(progress.view()).toBeNull();
    });

    it('clears the progress when the mode turns on mid-phase', async () => {
      const rows = [article(1), article(2)];
      let viewAtInterruption: SyncProgressView | null = null;
      sync.requestPass();
      await answerUntil(
        rows,
        (url) => url === '/api/entries/1',
        () => {
          viewAtInterruption = progress.view();
          mode.set('on');
        },
      );
      await serve(rows);

      expect(viewAtInterruption).toEqual(expect.objectContaining({ phase: 'texts' }));
      expect(progress.view()).toBeNull();
      expect(sync.running()).toBe(false);
    });

    it('starts a queued pass at the texts phase with fresh counts', async () => {
      const firstRows = [article(1), article(2)];
      sync.requestPass();
      await answerUntil(
        firstRows,
        (url) => url === '/api/entries/1/reader',
        () => sync.requestPass(),
      );
      await serve([...firstRows, article(3)]);

      const secondList = seen
        .map(({ line }) => line)
        .lastIndexOf('GET /api/entries?limit=100&view=kept');
      const secondPass = seen.slice(secondList);
      expect(secondPass[0].view).toBeNull();
      expect(secondPass.find(({ view }) => view !== null)?.view).toEqual(
        expect.objectContaining({ phase: 'texts', done: 0, total: 1 }),
      );
    });

    describe('under a rate limit', () => {
      beforeEach(() => {
        jest.useFakeTimers({ doNotFake: ['setImmediate', 'queueMicrotask', 'nextTick'] });
      });

      afterEach(() => jest.useRealTimers());

      async function answerTooManyRequests(rows: readonly KeptRow[]): Promise<void> {
        sync.requestPass();
        for (let attempt = 0; attempt < 50; attempt++) {
          const request = await nextRequest();
          if (request.request.url.endsWith('/reader')) {
            request.flush('', {
              status: HttpStatusCode.TooManyRequests,
              statusText: 'Too Many Requests',
              headers: { 'Retry-After': '2' },
            });
            for (let tick = 0; tick < 20; tick++) await macrotask();
            return;
          }
          answer(request, rows, {});
        }
        throw new Error('no extraction went out');
      }

      it('waits out a 429 on an extraction, then stores the article', async () => {
        await answerTooManyRequests([article(1)]);

        expect(progress.view()?.waitingUntil).toEqual(expect.any(Number));
        expect(http.match(() => true)).toEqual([]);
        await jest.advanceTimersByTimeAsync(2000);
        await serve([article(1)]);

        expect(extractions()).toHaveLength(2);
        expect(await library.findArticle(1)).not.toBeNull();
      });

      describe('with the real connectivity', () => {
        beforeEach(() => {
          TestBed.resetTestingModule();
          TestBed.configureTestingModule({
            providers: [
              provideHttpClient(withInterceptors([connectivityInterceptor])),
              provideHttpClientTesting(),
              { provide: API_BASE_URL, useValue: '' },
              { provide: AccountIdentity, useValue: { userId } },
              { provide: EntryRowCache, useValue: { keptChanges } },
            ],
          });
          http = TestBed.inject(HttpTestingController);
          library = TestBed.inject(OfflineLibrary);
          sync = TestBed.inject(OfflineSync);
          progress = TestBed.inject(SyncProgress);
          TestBed.inject(ConnectivityService).applySettings('automatic', OFFLINE_AFTER_MS);
          http.expectOne('/api/health').flush({});
        });

        it('a 429 does not make the server unreachable', async () => {
          await answerTooManyRequests([article(1)]);

          expect(TestBed.inject(ConnectivityService).unreachable()).toBe(false);
          await jest.advanceTimersByTimeAsync(2000);
          await serve([article(1)]);
          expect(extractions()).toHaveLength(2);
        });
      });
    });
  });

  describe('images', () => {
    const pictured = (id: number) => ({
      ...article(id),
      imageUrl: `https://img.test/${id}.png`,
      imageRenditions: [],
      media: [],
    });

    function proxied(): string[] {
      return requested.filter((line) => line.startsWith('GET /api/image-proxy'));
    }

    it('are not downloaded while the switch is off', async () => {
      await runPass([pictured(1)]);

      expect(proxied()).toEqual([]);
      expect(library.imageUrls().size).toBe(0);
    });

    it('count into the estimate of the texts and articles phases', async () => {
      TestBed.inject(OfflineImagesSetting).setEnabled(true);
      const startPhase = jest.spyOn(progress, 'startPhase');

      await runPass([pictured(1), pictured(2)]);

      expect(startPhase).toHaveBeenCalledWith('texts', 2, { articles: 2, images: 2 });
      expect(startPhase).toHaveBeenCalledWith('articles', 2, { images: 2 });
    });

    it('count nothing into the estimate while the switch is off', async () => {
      const startPhase = jest.spyOn(progress, 'startPhase');

      await runPass([pictured(1)]);

      expect(startPhase).toHaveBeenCalledWith('texts', 1, { articles: 1, images: 0 });
      expect(startPhase).toHaveBeenCalledWith('articles', 1, { images: 0 });
    });

    it('are downloaded as the last step while the switch is on', async () => {
      TestBed.inject(OfflineImagesSetting).setEnabled(true);

      await runPass([pictured(1)]);

      expect(requested.at(-1)).toBe('GET /api/image-proxy?url=https://img.test/1.png&for=offline');
      expect(proxied()).toHaveLength(1);
      expect(library.imageUrls()).toEqual(new Set(['https://img.test/1.png']));
    });
  });

  describe('an extraction waiting for the pace window', () => {
    const rows = Array.from({ length: READER_PER_WINDOW + 1 }, (_, index) => article(index + 1));
    const waitingId = READER_PER_WINDOW + 1;

    beforeEach(() => {
      jest.useFakeTimers({ doNotFake: ['setImmediate', 'queueMicrotask', 'nextTick'] });
    });

    afterEach(() => jest.useRealTimers());

    async function fillTheWindow(): Promise<void> {
      sync.start();
      const attempts = 20 * READER_PER_WINDOW;
      for (
        let attempt = 0;
        attempt < attempts && extractions().length < READER_PER_WINDOW;
        attempt++
      ) {
        for (const request of http.match(() => true)) {
          record(request);
          answer(request, rows, {});
        }
        await macrotask();
      }
      for (let attempt = 0; attempt < 20; attempt++) await macrotask();
      expect(extractions()).toHaveLength(READER_PER_WINDOW);
      expect(http.match(() => true)).toEqual([]);
    }

    it('is not sent once its entry was unkept meanwhile', async () => {
      await fillTheWindow();

      keptChanges.next({ entryId: waitingId, isKept: false });
      await jest.advanceTimersByTimeAsync(PACE_WINDOW_MS);
      await serve(rows);

      expect(requested).not.toContain(`GET /api/entries/${waitingId}/reader?for=offline`);
    });

    it('is not sent once the server turned unreachable meanwhile', async () => {
      await fillTheWindow();

      unreachable.set(true);
      await jest.advanceTimersByTimeAsync(PACE_WINDOW_MS);
      await serve(rows);

      expect(requested).not.toContain(`GET /api/entries/${waitingId}/reader?for=offline`);
    });
  });
});
