import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { anEntry } from '../../../testing/entry-testing';
import { aReaderArticle } from '../../../testing/reader-content-testing';
import { EntryDto } from '../../reader/models';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineItem } from '../library/offline-records';
import { OfflineReading } from './offline-reading.service';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { ConnectivityService } from '../connectivity.service';

const LABEL = { id: 7, name: 'Later', color: null, icon: null };

function item(entry: EntryDto): OfflineItem {
  return { entryId: entry.id, entry, enteredAt: entry.id };
}

const SAVED = {
  text: 'Saved.',
  source: 'reader' as const,
  model: 'Mistral Small',
  createdAt: '2026-12-12T10:00:00Z',
};

describe('OfflineReading', () => {
  let library: {
    listItems: jest.Mock;
    findItem: jest.Mock;
    findBody: jest.Mock;
    findArticle: jest.Mock;
    isStored: jest.Mock;
    putArticle: jest.Mock;
    putBody: jest.Mock;
    findLinkArticle: jest.Mock;
    replaceLinkArticleContent: jest.Mock;
    findOwner: jest.Mock;
  };
  let userId: WritableSignal<number | null>;
  let unreachable: WritableSignal<boolean>;
  let reading: OfflineReading;

  beforeEach(() => {
    library = {
      listItems: jest.fn().mockResolvedValue([]),
      findItem: jest.fn().mockResolvedValue(null),
      findBody: jest.fn().mockResolvedValue(null),
      findArticle: jest.fn().mockResolvedValue(null),
      isStored: jest.fn(async (id: number) => id === 1),
      putArticle: jest.fn().mockResolvedValue(undefined),
      putBody: jest.fn().mockResolvedValue(undefined),
      findLinkArticle: jest.fn().mockResolvedValue(null),
      replaceLinkArticleContent: jest.fn().mockResolvedValue(undefined),
      findOwner: jest.fn().mockResolvedValue(1),
    };
    userId = signal<number | null>(1);
    unreachable = signal(false);
    TestBed.configureTestingModule({
      providers: [
        { provide: OfflineLibrary, useValue: library },
        provideAccountIdentity(userId),
        { provide: ConnectivityService, useValue: { unreachable } },
      ],
    });
    reading = TestBed.inject(OfflineReading);
  });

  describe('buildKeptPage', () => {
    const older = anEntry({ id: 1, publishedAt: '2026-01-01T00:00:00Z', labels: [LABEL] });
    const newer = anEntry({ id: 2, publishedAt: '2026-03-01T00:00:00Z', labels: [] });
    const undated = anEntry({
      id: 3,
      publishedAt: null,
      createdAt: '2026-02-01T00:00:00Z',
      labels: [LABEL],
    });

    beforeEach(() => library.listItems.mockResolvedValue([older, newer, undated].map(item)));

    const idsOf = (page: { items: { id: number }[] } | null) =>
      page?.items.map((listed) => listed.id);

    it('is null when the library holds nothing', async () => {
      library.listItems.mockResolvedValue([]);
      expect(await reading.buildKeptPage({ view: 'kept' })).toBeNull();
    });

    it('lists every stored entry newest kept first, with no next page', async () => {
      library.listItems.mockResolvedValue(
        [
          { ...older, keptAt: '2026-12-03T00:00:00Z' },
          { ...newer, keptAt: '2026-12-01T00:00:00Z' },
          { ...undated, keptAt: '2026-12-02T00:00:00Z' },
        ].map(item),
      );
      const page = await reading.buildKeptPage({ view: 'kept' });
      expect(idsOf(page)).toEqual([1, 3, 2]);
      expect(page?.nextCursor).toBeNull();
    });

    it('sorts an entry stored before its kept time was sent by its effective date', async () => {
      const page = await reading.buildKeptPage({ view: 'kept' });
      expect(idsOf(page)).toEqual([2, 3, 1]);
    });

    it('sorts a future-dated entry by its fetch time, as the server does', async () => {
      const futureDated = anEntry({
        id: 4,
        publishedAt: '2030-01-01T00:00:00Z',
        createdAt: '2026-02-15T00:00:00Z',
        labels: [],
      });
      library.listItems.mockResolvedValue([older, newer, undated, futureDated].map(item));
      const page = await reading.buildKeptPage({ view: 'kept' });
      expect(idsOf(page)).toEqual([2, 4, 3, 1]);
    });

    it('lists oldest first when the query asks for it', async () => {
      const page = await reading.buildKeptPage({ view: 'kept', order: 'oldest' });
      expect(idsOf(page)).toEqual([1, 3, 2]);
    });

    it('narrows to one label', async () => {
      const page = await reading.buildKeptPage({ view: 'kept', label: 7 });
      expect(idsOf(page)).toEqual([3, 1]);
    });

    it('narrows to the unlabeled entries', async () => {
      const page = await reading.buildKeptPage({ view: 'kept', label: 'unlabeled' });
      expect(idsOf(page)).toEqual([2]);
    });
  });

  describe('findArticle', () => {
    const article = aReaderArticle({ url: 'https://x/1' });

    beforeEach(() =>
      library.findArticle.mockImplementation(async (id: number) =>
        id === 1 ? { entryId: 1, content: article, readerVersion: 'v1' } : null,
      ),
    );

    it('serves a stored article while the reader version is unknown', async () => {
      expect(await reading.findArticle(1)).toEqual(article);
      expect(await reading.findArticle(2)).toBeNull();
    });

    it('serves a stored article made under the current reader version', async () => {
      TestBed.inject(ReaderOutputVersion).current.set('v1');
      expect(await reading.findArticle(1)).toEqual(article);
    });

    it('online with a newer reader version, fetches instead of serving the stored copy', async () => {
      TestBed.inject(ReaderOutputVersion).current.set('v2');
      expect(await reading.findArticle(1)).toBeNull();
    });

    it('serves a stored article from an older reader version while the server is unreachable', async () => {
      TestBed.inject(ReaderOutputVersion).current.set('v2');
      unreachable.set(true);
      expect(await reading.findArticle(1)).toEqual(article);
    });
  });

  describe('link articles', () => {
    const URL = 'https://x/story';
    const article = aReaderArticle({ url: URL });
    const stored = { url: URL, content: article, readerVersion: 'v1', entryIds: [4, 5] };

    beforeEach(() => library.findLinkArticle.mockResolvedValue(stored));

    it('serves a stored link article', async () => {
      expect(await reading.findLinkArticle(URL)).toEqual(article);
      TestBed.inject(ReaderOutputVersion).current.set('v1');
      expect(await reading.findLinkArticle(URL)).toEqual(article);
    });

    it('serves a stale link article while unreachable', async () => {
      TestBed.inject(ReaderOutputVersion).current.set('v2');
      unreachable.set(true);
      expect(await reading.findLinkArticle(URL)).toEqual(article);
    });

    it('does not serve a stale link article while reachable', async () => {
      TestBed.inject(ReaderOutputVersion).current.set('v2');
      expect(await reading.findLinkArticle(URL)).toBeNull();
    });

    it("does not serve another account's link article", async () => {
      userId.set(2);
      expect(await reading.findLinkArticle(URL)).toBeNull();
    });

    it('replaces the stored link article content under the current reader version', async () => {
      TestBed.inject(ReaderOutputVersion).current.set('v9');
      const fresh = aReaderArticle({ url: 'https://x/fresh' });
      await reading.updateLinkArticle(URL, fresh);
      expect(library.replaceLinkArticleContent).toHaveBeenCalledWith(URL, {
        content: fresh,
        readerVersion: 'v9',
      });
      expect(library.findLinkArticle).not.toHaveBeenCalled();
    });

    it("writes no link article to another account's library", async () => {
      userId.set(2);
      await reading.updateLinkArticle(URL, article);
      expect(library.replaceLinkArticleContent).not.toHaveBeenCalled();
    });
  });

  describe('when another account owns the library', () => {
    beforeEach(() => {
      library.listItems.mockResolvedValue([item(anEntry({ id: 1 }))]);
      library.findArticle.mockResolvedValue({
        entryId: 1,
        content: aReaderArticle(),
        readerVersion: null,
      });
      library.findBody.mockResolvedValue({
        entryId: 1,
        detail: { contentHtml: '<p>x</p>', chapters: [], transcript: null },
      });
      library.findItem.mockResolvedValue(item(anEntry({ id: 1 })));
      userId.set(2);
    });

    it('reads nothing of it', async () => {
      expect(await reading.buildKeptPage({ view: 'kept' })).toBeNull();
      expect(await reading.findArticle(1)).toBeNull();
      expect(await reading.findBody(1)).toBeNull();
      expect(await reading.findEntry(1)).toBeNull();
    });

    it('writes nothing to it', async () => {
      await reading.updateArticle(1, aReaderArticle());
      expect(library.putArticle).not.toHaveBeenCalled();
    });

    it('reads it while the account is not yet known', async () => {
      userId.set(null);
      expect(await reading.buildKeptPage({ view: 'kept' })).not.toBeNull();
      expect(await reading.findEntry(1)).not.toBeNull();
    });

    it('reads nothing while no owner is recorded', async () => {
      userId.set(1);
      library.findOwner.mockResolvedValue(null);
      expect(await reading.buildKeptPage({ view: 'kept' })).toBeNull();
      expect(await reading.findBody(1)).toBeNull();
    });
  });

  it('finds a stored body and entry', async () => {
    const detail = { contentHtml: '<p>x</p>', chapters: [], transcript: null };
    const entry = anEntry({ id: 1, isKept: true });
    library.findBody.mockImplementation(async (id: number) =>
      id === 1 ? { entryId: 1, detail } : null,
    );
    library.findItem.mockImplementation(async (id: number) => (id === 1 ? item(entry) : null));
    expect(await reading.findBody(1)).toEqual({ detail, aiSummary: null });
    expect(await reading.findEntry(1)).toEqual(entry);
    expect(await reading.findBody(2)).toBeNull();
    expect(await reading.findEntry(2)).toBeNull();
  });

  it('reads the summary stored with a body back', async () => {
    const detail = { contentHtml: '<p>x</p>', chapters: [], transcript: null };
    library.findBody.mockResolvedValue({ entryId: 1, detail, aiSummary: SAVED });

    expect(await reading.findBody(1)).toEqual({ detail, aiSummary: SAVED });
  });

  it('keeps a written summary with a stored body only', async () => {
    const detail = { contentHtml: '<p>x</p>', chapters: [], transcript: null };
    library.findBody.mockImplementation(async (id: number) =>
      id === 1 ? { entryId: 1, detail } : null,
    );

    await reading.keepSummary(1, SAVED);
    await reading.keepSummary(2, SAVED);

    expect(library.putBody).toHaveBeenCalledTimes(1);
    expect(library.putBody).toHaveBeenCalledWith({ entryId: 1, detail, aiSummary: SAVED });
  });

  it('keeps a written summary with a stored link article under its own reader version', async () => {
    const article = aReaderArticle({ url: 'https://x/link' });
    library.findLinkArticle.mockResolvedValue({
      url: 'https://x/link',
      content: article,
      entryIds: [1],
      readerVersion: 'v1',
    });

    await reading.keepLinkSummary('https://x/link', SAVED);

    expect(library.replaceLinkArticleContent).toHaveBeenCalledWith('https://x/link', {
      content: { ...article, aiSummary: SAVED },
      readerVersion: 'v1',
    });
  });

  it('reads nothing back for an entry it does not hold', async () => {
    expect(await reading.findArticle(2)).toBeNull();
    expect(await reading.findBody(2)).toBeNull();
    expect(await reading.findEntry(2)).toBeNull();
    expect(library.findArticle).not.toHaveBeenCalled();
    expect(library.findBody).not.toHaveBeenCalled();
    expect(library.findItem).not.toHaveBeenCalled();
  });

  it('replaces a stored article with a reloaded one under the current reader version', async () => {
    TestBed.inject(ReaderOutputVersion).current.set('v9');
    const article = aReaderArticle({ url: 'https://x/fresh' });

    await reading.updateArticle(1, article);
    await reading.updateArticle(2, article);

    expect(library.putArticle).toHaveBeenCalledTimes(1);
    expect(library.putArticle).toHaveBeenCalledWith({
      entryId: 1,
      content: article,
      readerVersion: 'v9',
    });
  });
});
