import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { NEVER, Subject, TimeoutError, firstValueFrom, of } from 'rxjs';
import { ReaderContentService } from './reader-content.service';
import { ReaderCacheService } from './reader-cache.service';
import { ReaderApi } from '../../reader-api';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { A_READER_TOKEN } from '../../../../testing/entry-testing';
import { aReaderArticle, aReaderFailure } from '../../../../testing/reader-content-testing';
import { ReaderOutputVersion } from '../../../core/http/reader-output-version';
import { ReaderContent } from '../../models';
import { OfflineReading } from '../../../offline/reading/offline-reading.service';

const ARTICLE = aReaderArticle({ url: 'https://x/1' });

describe('ReaderContentService', () => {
  let apiGet: jest.Mock;
  let signedApiGet: jest.Mock;
  let cacheGet: jest.Mock;
  let cachePut: jest.Mock;
  let cacheDelete: jest.Mock;
  let findArticle: jest.Mock;
  let updateArticle: jest.Mock;
  let findLinkArticle: jest.Mock;
  let updateLinkArticle: jest.Mock;
  let userId: WritableSignal<number | null>;

  beforeEach(() => {
    userId = signal<number | null>(1);
    apiGet = jest.fn();
    signedApiGet = jest.fn();
    cacheGet = jest.fn();
    cachePut = jest.fn().mockResolvedValue(undefined);
    cacheDelete = jest.fn().mockResolvedValue(undefined);
    findArticle = jest.fn().mockResolvedValue(null);
    updateArticle = jest.fn().mockResolvedValue(undefined);
    findLinkArticle = jest.fn().mockResolvedValue(null);
    updateLinkArticle = jest.fn().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      providers: [
        ReaderContentService,
        provideAccountIdentity(userId),
        {
          provide: ReaderApi,
          useValue: { readerContent: apiGet, signedReaderContent: signedApiGet },
        },
        {
          provide: ReaderCacheService,
          useValue: { get: cacheGet, put: cachePut, delete: cacheDelete },
        },
        {
          provide: OfflineReading,
          useValue: { findArticle, updateArticle, findLinkArticle, updateLinkArticle },
        },
      ],
    });
  });

  afterEach(() => jest.useRealTimers());

  describe('the offline library (#2830)', () => {
    const STORED = aReaderArticle({ url: 'https://x/stored' });

    it('serves a stored article while the reader version is unknown', async () => {
      expect(TestBed.inject(ReaderOutputVersion).current()).toBeNull();
      cacheGet.mockResolvedValue(null);
      findArticle.mockResolvedValue(STORED);
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).load(1));
      expect(result).toEqual(STORED);
      expect(findArticle).toHaveBeenCalledWith(1);
      expect(apiGet).not.toHaveBeenCalled();
    });

    it('waits no more than 2 s for the library and the cache together (#814)', async () => {
      jest.useFakeTimers();
      findArticle.mockReturnValue(new Promise(() => undefined));
      cacheGet.mockReturnValue(new Promise(() => undefined));
      apiGet.mockReturnValue(of(ARTICLE));
      const loaded = firstValueFrom(TestBed.inject(ReaderContentService).load(1));
      await jest.advanceTimersByTimeAsync(2_000);
      expect(apiGet).toHaveBeenCalledWith(1);
      await expect(loaded).resolves.toEqual(ARTICLE);
    });

    it('prefers the stored article to the cache, online too', async () => {
      cacheGet.mockResolvedValue(ARTICLE);
      findArticle.mockResolvedValue(STORED);
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).load(1));
      expect(result).toEqual(STORED);
    });

    it('falls back to the cache, then the network, for an article it does not hold', async () => {
      cacheGet.mockResolvedValue(null);
      apiGet.mockReturnValue(of(ARTICLE));
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).load(1));
      expect(result).toEqual(ARTICLE);
      expect(cacheGet).toHaveBeenCalledWith(1);
    });

    it('reloads past the library and stores the fresh article for the next open', async () => {
      findArticle.mockResolvedValue(STORED);
      apiGet.mockReturnValue(of(ARTICLE));
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).reload(1));
      expect(result).toEqual(ARTICLE);
      expect(findArticle).not.toHaveBeenCalled();
      expect(updateArticle).toHaveBeenCalledWith(1, ARTICLE);
    });

    it('stores no failed reload', async () => {
      apiGet.mockReturnValue(of(aReaderFailure()));
      signedApiGet.mockReturnValue(of(aReaderFailure()));
      const service = TestBed.inject(ReaderContentService);
      await firstValueFrom(service.reload(1));
      await firstValueFrom(service.reload({ url: 'https://x/story', token: A_READER_TOKEN }));
      expect(updateArticle).not.toHaveBeenCalled();
      expect(updateLinkArticle).not.toHaveBeenCalled();
    });

    it('the reader opens a link card from the stored copy', async () => {
      const link = { url: 'https://x/story', token: A_READER_TOKEN };
      cacheGet.mockResolvedValue(null);
      findLinkArticle.mockResolvedValue(STORED);
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).load(link));
      expect(result).toEqual(STORED);
      expect(findLinkArticle).toHaveBeenCalledWith('https://x/story');
      expect(findArticle).not.toHaveBeenCalled();
      expect(signedApiGet).not.toHaveBeenCalled();
    });

    it('a reload replaces the stored link article', async () => {
      const link = { url: 'https://x/story', token: A_READER_TOKEN };
      signedApiGet.mockReturnValue(of(ARTICLE));
      await firstValueFrom(TestBed.inject(ReaderContentService).reload(link));
      expect(updateLinkArticle).toHaveBeenCalledWith('https://x/story', ARTICLE);
      expect(updateArticle).not.toHaveBeenCalled();
    });
  });

  it('serves a cache hit without calling the API', async () => {
    cacheGet.mockResolvedValue(ARTICLE);
    const service = TestBed.inject(ReaderContentService);
    const result = await firstValueFrom(service.load(1));
    expect(result).toEqual(ARTICLE);
    expect(apiGet).not.toHaveBeenCalled();
  });

  it('calls the API when the cache does not answer in time', async () => {
    jest.useFakeTimers();
    cacheGet.mockReturnValue(new Promise(() => undefined)); // stuck behind a blocked upgrade
    apiGet.mockReturnValue(of(ARTICLE));
    const service = TestBed.inject(ReaderContentService);
    const loaded = firstValueFrom(service.load(1));
    // Well under the 30 s load timeout.
    await jest.advanceTimersByTimeAsync(5_000);
    await expect(loaded).resolves.toEqual(ARTICLE);
  });

  it('gives up on a fetch that never answers', async () => {
    jest.useFakeTimers();
    cacheGet.mockResolvedValue(null);
    apiGet.mockReturnValue(NEVER);
    const loaded = firstValueFrom(TestBed.inject(ReaderContentService).load(1));
    const rejection = expect(loaded).rejects.toBeInstanceOf(TimeoutError);
    await jest.advanceTimersByTimeAsync(30_000);
    await rejection;
  });

  it('fetches and caches on a miss', async () => {
    cacheGet.mockResolvedValue(null);
    apiGet.mockReturnValue(of(ARTICLE));
    const service = TestBed.inject(ReaderContentService);
    const result = await firstValueFrom(service.load(1));
    expect(result).toEqual(ARTICLE);
    expect(cachePut).toHaveBeenCalledWith(1, ARTICLE);
  });

  describe('when the account changes during a load (#2999)', () => {
    const LINK = { url: 'https://x/story', token: A_READER_TOKEN };
    let answer: Subject<ReaderContent>;

    beforeEach(() => {
      answer = new Subject<ReaderContent>();
      apiGet.mockReturnValue(answer);
      signedApiGet.mockReturnValue(answer);
      cacheGet.mockResolvedValue(null);
    });

    async function answerToAnotherAccount(loaded: Promise<ReaderContent>): Promise<void> {
      await new Promise((resolve) => setTimeout(resolve));
      expect(answer.observed).toBe(true);
      userId.set(2);
      answer.next(ARTICLE);
      answer.complete();
      await loaded;
    }

    it.each([1, LINK])('caches nothing for the new account: %o', async (target) => {
      const service = TestBed.inject(ReaderContentService);

      await answerToAnotherAccount(firstValueFrom(service.load(target)));

      expect(cachePut).not.toHaveBeenCalled();
    });

    it.each([1, LINK])('replaces no stored copy on a reload: %o', async (target) => {
      const service = TestBed.inject(ReaderContentService);

      await answerToAnotherAccount(firstValueFrom(service.reload(target)));

      expect(cachePut).not.toHaveBeenCalled();
      expect(updateArticle).not.toHaveBeenCalled();
      expect(updateLinkArticle).not.toHaveBeenCalled();
    });
  });

  it('does not cache a failure', async () => {
    cacheGet.mockResolvedValue(null);
    apiGet.mockReturnValue(of(aReaderFailure()));
    const service = TestBed.inject(ReaderContentService);
    await firstValueFrom(service.load(1));
    expect(cachePut).not.toHaveBeenCalled();
  });

  it('reload deletes the cache then fetches from the API even on a prior hit', async () => {
    apiGet.mockReturnValue(of(ARTICLE));
    const service = TestBed.inject(ReaderContentService);
    const result = await firstValueFrom(service.reload(1));
    expect(cacheDelete).toHaveBeenCalledWith(1);
    expect(apiGet).toHaveBeenCalledWith(1);
    expect(result).toEqual(ARTICLE);
    expect(cachePut).toHaveBeenCalledWith(1, ARTICLE);
  });

  it('reload does not cache a failed refetch', async () => {
    apiGet.mockReturnValue(of(aReaderFailure()));
    const service = TestBed.inject(ReaderContentService);
    await firstValueFrom(service.reload(1));
    expect(cacheDelete).toHaveBeenCalledWith(1);
    expect(cachePut).not.toHaveBeenCalled();
  });

  describe('keeping a link page’s summary', () => {
    const LINK = { url: 'https://x/link', token: A_READER_TOKEN };
    const SAVED = {
      text: 'Saved.',
      source: 'reader' as const,
      model: 'Mistral Small',
      createdAt: '2026-12-12T10:00:00Z',
    };
    let keepLinkSummary: jest.Mock;

    beforeEach(() => {
      keepLinkSummary = jest.fn().mockResolvedValue(undefined);
      TestBed.overrideProvider(OfflineReading, {
        useValue: {
          findArticle,
          updateArticle,
          findLinkArticle,
          updateLinkArticle,
          keepLinkSummary,
        },
      });
    });

    it('rides on the cached copy and the stored one', async () => {
      cacheGet.mockResolvedValue(ARTICLE);

      await TestBed.inject(ReaderContentService).keepSummary(LINK, SAVED);

      expect(cacheGet).toHaveBeenCalledWith('url:https://x/link');
      expect(cachePut).toHaveBeenCalledWith('url:https://x/link', { ...ARTICLE, aiSummary: SAVED });
      expect(keepLinkSummary).toHaveBeenCalledWith('https://x/link', SAVED);
    });

    it('keeps nothing for an account that signs in meanwhile', async () => {
      cacheGet.mockResolvedValue(ARTICLE);

      const keeping = TestBed.inject(ReaderContentService).keepSummary(LINK, SAVED);
      userId.set(2);
      await keeping;

      expect(cachePut).not.toHaveBeenCalled();
      expect(keepLinkSummary).not.toHaveBeenCalled();
    });

    it('answers it at once, before the cache has been written', () => {
      cacheGet.mockReturnValue(new Promise(() => undefined));
      const reader = TestBed.inject(ReaderContentService);

      void reader.keepSummary(LINK, SAVED);

      expect(reader.findKeptSummary(LINK.url)).toEqual(SAVED);
      expect(reader.findKeptSummary('https://x/other')).toBeNull();
    });

    it('caches nothing the cache did not hold', async () => {
      cacheGet.mockResolvedValue(null);

      await TestBed.inject(ReaderContentService).keepSummary(LINK, SAVED);

      expect(cachePut).not.toHaveBeenCalled();
    });
  });

  describe('handing a link page’s text to the entry saved from it', () => {
    const LINK = { url: 'https://x/link', token: A_READER_TOKEN };
    const LINK_KEY = 'url:https://x/link';

    function answerCache(answers: Record<string, ReaderContent | null>): void {
      cacheGet.mockImplementation((key: string | number) => Promise.resolve(answers[key] ?? null));
    }

    it('hands a link page’s text to the entry saved from it', async () => {
      answerCache({ [LINK_KEY]: ARTICLE });

      await firstValueFrom(TestBed.inject(ReaderContentService).handToEntry(LINK, 12));

      expect(cachePut).toHaveBeenCalledWith(12, ARTICLE);
    });

    it('leaves the text an entry already has', async () => {
      answerCache({ [LINK_KEY]: ARTICLE, 12: ARTICLE });

      await firstValueFrom(TestBed.inject(ReaderContentService).handToEntry(LINK, 12));

      expect(cachePut).not.toHaveBeenCalled();
    });

    it('hands nothing over when the page is not stored', async () => {
      answerCache({});

      await firstValueFrom(TestBed.inject(ReaderContentService).handToEntry(LINK, 12));

      expect(cachePut).not.toHaveBeenCalled();
    });

    it('does not hold the swap back when the store hangs', async () => {
      jest.useFakeTimers();
      cacheGet.mockReturnValue(new Promise(() => undefined));
      const done = jest.fn();

      TestBed.inject(ReaderContentService).handToEntry(LINK, 12).subscribe(done);
      await jest.advanceTimersByTimeAsync(1_999);
      expect(done).not.toHaveBeenCalled();
      await jest.advanceTimersByTimeAsync(1);

      expect(done).toHaveBeenCalledTimes(1);
      expect(cachePut).not.toHaveBeenCalled();
    });

    it('still answers when the store fails', async () => {
      cacheGet.mockRejectedValue(new Error('blocked'));

      await expect(
        firstValueFrom(TestBed.inject(ReaderContentService).handToEntry(LINK, 12)),
      ).resolves.toBeUndefined();
    });

    it('hands nothing to another account', async () => {
      let answer: (article: ReaderContent) => void = () => undefined;
      cacheGet.mockImplementation((key: string | number) =>
        key === LINK_KEY
          ? new Promise<ReaderContent>((resolve) => (answer = resolve))
          : Promise.resolve(null),
      );

      const handed = firstValueFrom(TestBed.inject(ReaderContentService).handToEntry(LINK, 12));
      userId.set(2);
      answer(ARTICLE);
      await handed;

      expect(cachePut).not.toHaveBeenCalled();
    });
  });

  describe('signed urls', () => {
    const LINK = { url: 'https://x/story', token: A_READER_TOKEN };

    it('serves a cached signed url without calling the API', async () => {
      cacheGet.mockResolvedValue(ARTICLE);
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).load(LINK));
      expect(result).toEqual(ARTICLE);
      expect(cacheGet).toHaveBeenCalledWith('url:https://x/story');
      expect(signedApiGet).not.toHaveBeenCalled();
    });

    it('fetches a missing signed url and caches it under its url key', async () => {
      cacheGet.mockResolvedValue(null);
      signedApiGet.mockReturnValue(of(ARTICLE));
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).load(LINK));
      expect(result).toEqual(ARTICLE);
      expect(signedApiGet).toHaveBeenCalledWith(LINK);
      expect(cachePut).toHaveBeenCalledWith('url:https://x/story', ARTICLE);
    });

    it('does not cache a failed signed url', async () => {
      cacheGet.mockResolvedValue(null);
      signedApiGet.mockReturnValue(of(aReaderFailure()));
      await firstValueFrom(TestBed.inject(ReaderContentService).load(LINK));
      expect(cachePut).not.toHaveBeenCalled();
    });

    it('reload deletes the url key, then fetches and re-caches', async () => {
      signedApiGet.mockReturnValue(of(ARTICLE));
      const result = await firstValueFrom(TestBed.inject(ReaderContentService).reload(LINK));
      expect(cacheDelete).toHaveBeenCalledWith('url:https://x/story');
      expect(result).toEqual(ARTICLE);
      expect(cachePut).toHaveBeenCalledWith('url:https://x/story', ARTICLE);
    });
  });
});
