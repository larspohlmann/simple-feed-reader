import { TestBed } from '@angular/core/testing';
import { anEntry } from '../../../testing/entry-testing';
import { aReaderArticle } from '../../../testing/reader-content-testing';
import { EntryDto } from '../../reader/models';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineItem } from '../library/offline-records';
import { OfflineReading } from './offline-reading.service';

const LABEL = { id: 7, name: 'Later', color: null, icon: null };

function item(entry: EntryDto): OfflineItem {
  return { entryId: entry.id, entry, enteredAt: entry.id };
}

describe('OfflineReading', () => {
  let library: {
    listItems: jest.Mock;
    findItem: jest.Mock;
    findBody: jest.Mock;
    findArticle: jest.Mock;
  };
  let reading: OfflineReading;

  beforeEach(() => {
    library = {
      listItems: jest.fn().mockResolvedValue([]),
      findItem: jest.fn().mockResolvedValue(null),
      findBody: jest.fn().mockResolvedValue(null),
      findArticle: jest.fn().mockResolvedValue(null),
    };
    TestBed.configureTestingModule({ providers: [{ provide: OfflineLibrary, useValue: library }] });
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

    it('lists every stored entry newest first by its effective date, with no next page', async () => {
      const page = await reading.buildKeptPage({ view: 'kept' });
      expect(idsOf(page)).toEqual([2, 3, 1]);
      expect(page?.nextCursor).toBeNull();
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

  it('finds a stored article whatever reader version made it', async () => {
    const article = aReaderArticle({ url: 'https://x/1' });
    library.findArticle.mockImplementation(async (id: number) =>
      id === 1 ? { entryId: 1, content: article, readerVersion: 'old' } : null,
    );
    expect(await reading.findArticle(1)).toEqual(article);
    expect(await reading.findArticle(2)).toBeNull();
  });

  it('finds a stored body and entry', async () => {
    const detail = { contentHtml: '<p>x</p>', chapters: [], transcript: null };
    const entry = anEntry({ id: 1, isKept: true });
    library.findBody.mockImplementation(async (id: number) =>
      id === 1 ? { entryId: 1, detail } : null,
    );
    library.findItem.mockImplementation(async (id: number) => (id === 1 ? item(entry) : null));
    expect(await reading.findBody(1)).toEqual(detail);
    expect(await reading.findEntry(1)).toEqual(entry);
    expect(await reading.findBody(2)).toBeNull();
    expect(await reading.findEntry(2)).toBeNull();
  });
});
