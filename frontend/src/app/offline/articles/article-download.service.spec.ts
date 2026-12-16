import { useFreshIndexedDatabase } from '../../../testing/fake-indexeddb-testing';
import { HttpRequest, provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { aLinkCard, anEntry } from '../../../testing/entry-testing';
import { aReaderArticle } from '../../../testing/reader-content-testing';
import { aThreadPost } from '../../../testing/thread-testing';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { shiftNow } from '../../../testing/clock-testing';
import { API_BASE_URL } from '../../core/api';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { EntryDto, ReaderArticle } from '../../reader/models';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineLinkArticle } from '../library/offline-records';
import { DownloadPass } from '../sync/download-pass';
import { FIRST_WAIT_MS } from '../sync/fetch-backoff.service';
import { ARTICLE_WORKERS } from '../sync/run-concurrently';
import { SyncProgress } from '../sync/sync-progress.service';
import { ArticleDownload } from './article-download.service';

const realSetTimeout = globalThis.setTimeout;
const STORY = 'https://news.test/story';
const OTHER = 'https://news.test/other';
const STORED: ReaderArticle = aReaderArticle({ url: STORY, title: 'stored' });

function linking(id: number, ...urls: string[]): EntryDto {
  return anEntry({ id, linkCards: urls.map((url) => aLinkCard({ url })) });
}

function storedLink(url: string, readerVersion: string, entryIds: number[]): OfflineLinkArticle {
  return {
    url,
    content: STORED,
    readerVersion,
    entryIds,
  };
}

interface RunOptions {
  failing?: readonly string[];
  refusing?: readonly string[];
  onLink?: (url: string) => void;
}

function linkOf({ request }: TestRequest): string | null {
  return request.url === '/api/reader' ? (request.body as { url: string }).url : null;
}

describe('ArticleDownload', () => {
  useFreshIndexedDatabase();

  let http: HttpTestingController;
  let library: OfflineLibrary;
  let download: ArticleDownload;
  let wanted: Set<number>;
  let interrupted: boolean;
  let requested: string[];
  let linkRequests: HttpRequest<unknown>[];
  let pass: DownloadPass;

  beforeEach(() => {
    localStorage.clear();
    wanted = new Set([1, 2, 3]);
    interrupted = false;
    requested = [];
    linkRequests = [];
    pass = {
      isStillWanted: (entryId) => wanted.has(entryId),
      isInterrupted: () => interrupted,
      waitUntil: () => undefined,
    };
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        provideAccountIdentity(),
      ],
    });
    http = TestBed.inject(HttpTestingController);
    library = TestBed.inject(OfflineLibrary);
    download = TestBed.inject(ArticleDownload);
    TestBed.inject(ReaderOutputVersion).current.set('v1');
  });

  afterEach(() => http.verify());

  function macrotask(): Promise<void> {
    return new Promise((resolve) => realSetTimeout(resolve, 0));
  }

  function answer(request: TestRequest, options: RunOptions): void {
    const { url } = request.request;
    if (options.refusing?.includes(linkOf(request) ?? url)) {
      request.flush(null, { status: 502, statusText: 'Bad Gateway' });
      return;
    }
    const failing = options.failing ?? [];
    if (url === '/api/reader') {
      const target = linkOf(request) ?? '';
      if (failing.includes(target)) {
        request.flush({ status: 'failed', url: null, reason: 'fetch', detail: null });
        return;
      }
      request.flush({ status: 'ok', url: target, title: target, contentHtml: `<p>${target}</p>` });
      return;
    }
    if (/^\/api\/entries\/\d+\/reader$/.test(url)) {
      request.flush({ status: 'ok', url, title: url, contentHtml: '<p>entry</p>' });
      return;
    }
    const detail = /^\/api\/entries\/(\d+)$/.exec(url);
    if (detail) {
      request.flush({
        entry: { id: Number(detail[1]), contentHtml: '', chapters: [], transcript: null },
        completed: {},
      });
      return;
    }
    throw new Error(`unexpected request ${url}`);
  }

  async function run(entries: readonly EntryDto[], options: RunOptions = {}): Promise<void> {
    let finished = false;
    const done = download.run(entries, pass, 0).finally(() => (finished = true));
    for (let attempt = 0; attempt < 500 && !finished; attempt++) {
      for (const request of http.match(() => true)) {
        requested.push(request.request.urlWithParams);
        if (request.request.url === '/api/reader') {
          linkRequests.push(request.request);
          options.onLink?.(linkOf(request) ?? '');
        }
        answer(request, options);
      }
      await macrotask();
    }
    await done;
  }

  it("stores the article behind a kept post's link card", async () => {
    await run([linking(1, STORY)]);

    expect(linkRequests).toHaveLength(1);
    const [sent] = linkRequests;
    expect(sent.method).toBe('POST');
    expect(sent.urlWithParams).toBe('/api/reader');
    expect(sent.body).toEqual({
      url: STORY,
      token: aLinkCard().readerToken,
      for: 'offline',
    });
    expect(await library.findLinkArticle(STORY)).toEqual(
      expect.objectContaining({ url: STORY, readerVersion: 'v1', entryIds: [1] }),
    );
  });

  it('takes the card of a thread reply too', async () => {
    await run([anEntry({ id: 1, thread: [aThreadPost({ linkCard: aLinkCard({ url: OTHER }) })] })]);

    expect((await library.findLinkArticle(OTHER))?.entryIds).toEqual([1]);
  });

  it('counts link articles in the articles phase', async () => {
    const progress = TestBed.inject(SyncProgress);
    const startPhase = jest.spyOn(progress, 'startPhase');
    const article = anEntry({ id: 3, url: 'https://site.test/3' });

    await run([linking(1, STORY, OTHER), article]);

    expect(startPhase).toHaveBeenCalledWith('texts', 2, { articles: 3, images: 0 });
    expect(startPhase).toHaveBeenCalledWith('articles', 3, { images: 0 });
  });

  it('fetches a url linked by two entries once and owns it for both', async () => {
    await run([linking(1, STORY), linking(2, STORY)]);

    expect(linkRequests).toHaveLength(1);
    expect((await library.findLinkArticle(STORY))?.entryIds).toEqual([1, 2]);
  });

  it('claims a current stored link article without fetching', async () => {
    await library.putLinkArticle(storedLink(STORY, 'v1', [9]));

    await run([linking(1, STORY)]);

    expect(linkRequests).toEqual([]);
    expect((await library.findLinkArticle(STORY))?.entryIds).toEqual([9, 1]);
  });

  it('does not claim for an entry unkept while the plan reads the store', async () => {
    await library.putLinkArticle(storedLink(STORY, 'v1', [9]));
    const findLinkArticle = library.findLinkArticle.bind(library);
    jest.spyOn(library, 'findLinkArticle').mockImplementation(async (url) => {
      const stored = await findLinkArticle(url);
      wanted.delete(1);
      return stored;
    });

    await run([linking(1, STORY), linking(2, STORY)]);

    expect((await findLinkArticle(STORY))?.entryIds).toEqual([9, 2]);
  });

  it('claims a stale stored link article even when its refetch fails', async () => {
    await library.putLinkArticle(storedLink(STORY, 'v0', [9]));

    await run([linking(1, STORY)], { failing: [STORY] });

    expect(linkRequests).toHaveLength(1);
    expect((await library.findLinkArticle(STORY))?.entryIds).toEqual([9, 1]);
  });

  it('refetches a link article from an older reader version', async () => {
    await library.putLinkArticle(storedLink(STORY, 'v0', [1]));

    await run([linking(1, STORY)]);

    expect(linkRequests).toHaveLength(1);
    const stored = await library.findLinkArticle(STORY);
    expect(stored?.readerVersion).toBe('v1');
    expect(stored?.content.contentHtml).toBe(`<p>${STORY}</p>`);
  });

  it('does not store for an entry unkept during the fetch', async () => {
    await run([linking(1, STORY), linking(2, STORY, OTHER)], {
      onLink: () => wanted.delete(1),
    });

    expect((await library.findLinkArticle(STORY))?.entryIds).toEqual([2]);
  });

  it('stores nothing once every owner was unkept during the fetch', async () => {
    await run([linking(1, STORY)], { onLink: () => wanted.delete(1) });

    expect(linkRequests).toHaveLength(1);
    expect(await library.findLinkArticle(STORY)).toBeNull();
  });

  describe('after the server fails to answer', () => {
    afterEach(() => jest.restoreAllMocks());

    it('waits an hour before fetching the link article again', async () => {
      await run([linking(1, STORY)], { refusing: [STORY] });
      await run([linking(1, STORY)]);
      expect(linkRequests).toHaveLength(1);

      shiftNow(FIRST_WAIT_MS);
      await run([linking(1, STORY)]);

      expect(linkRequests).toHaveLength(2);
      expect(await library.findLinkArticle(STORY)).not.toBeNull();
    });

    it("waits an hour before extracting an entry's article again", async () => {
      const entry = anEntry({ id: 1, url: STORY });
      const extractions = () =>
        requested.filter((line) => line.startsWith('/api/entries/1/reader'));
      await run([entry], { refusing: ['/api/entries/1/reader'] });
      await run([entry]);
      expect(extractions()).toHaveLength(1);

      shiftNow(FIRST_WAIT_MS);
      await run([entry]);

      expect(extractions()).toHaveLength(2);
      expect(await library.findArticle(1)).not.toBeNull();
    });
  });

  it('waits before extracting an unextractable link again, but not past a new reader version', async () => {
    await run([linking(1, STORY)], { failing: [STORY] });
    await run([linking(1, STORY)]);

    expect(linkRequests).toHaveLength(1);
    expect(await library.findLinkArticle(STORY)).toBeNull();

    TestBed.inject(ReaderOutputVersion).current.set('v2');
    await run([linking(1, STORY)]);

    expect(linkRequests).toHaveLength(2);
    expect((await library.findLinkArticle(STORY))?.readerVersion).toBe('v2');
  });

  it('starts no further fetch once the pass is interrupted', async () => {
    const links = Array.from({ length: 6 }, (_, index) => `https://news.test/${index}`);

    await run([linking(1, ...links)], { onLink: () => (interrupted = true) });

    expect(linkRequests).toHaveLength(ARTICLE_WORKERS);
  });

  describe('with many entries', () => {
    const entries = Array.from({ length: 7 }, (_, index) =>
      anEntry({ id: index + 1, url: `https://news.test/${index + 1}` }),
    );

    beforeEach(() => (wanted = new Set(entries.map((entry) => entry.id))));

    it('fetches up to four texts and four articles at once', async () => {
      const mostInFlight = { texts: 0, articles: 0 };
      const done = download.run(entries, pass, 0);
      for (let attempt = 0; attempt < 500; attempt++) {
        const pending = http.match(() => true);
        const articles = pending.filter(({ request }) => request.url.endsWith('/reader')).length;
        mostInFlight.articles = Math.max(mostInFlight.articles, articles);
        mostInFlight.texts = Math.max(mostInFlight.texts, pending.length - articles);
        for (const request of pending) answer(request, {});
        await macrotask();
      }
      await done;

      expect(mostInFlight).toEqual({ texts: ARTICLE_WORKERS, articles: ARTICLE_WORKERS });
    });

    it('counts every download once on the progress, up to its total', async () => {
      const progress = TestBed.inject(SyncProgress);
      const seen: { phase: string; done: number; total: number }[] = [];
      const record = (): void => {
        const view = progress.view();
        if (view !== null) seen.push({ phase: view.phase, done: view.done, total: view.total });
      };
      jest.spyOn(progress, 'stepDone').mockImplementation(function (this: SyncProgress) {
        SyncProgress.prototype.stepDone.call(this);
        record();
      });

      await run(entries);

      for (const phase of ['texts', 'articles']) {
        const counts = seen.filter((view) => view.phase === phase);
        expect(counts.map((view) => view.done)).toEqual([1, 2, 3, 4, 5, 6, 7]);
        expect(counts.every((view) => view.total === entries.length)).toBe(true);
      }
    });
  });
});
