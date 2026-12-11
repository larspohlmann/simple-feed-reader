import { Provider, signal } from '@angular/core';
import { OfflineLibrary } from '../app/offline/library/offline-library.service';

/** An empty, already-open `OfflineLibrary`. The real one opens IndexedDB when injected, and the
 *  microtask that leaves in the Angular zone holds back the ticks a synchronous spec relies on. */
export function provideEmptyOfflineLibraryForTest(): Provider[] {
  const library = {
    ready: signal(true),
    stats: signal({ items: 0, itemsWithImages: 0, imageBytes: 0 }),
    imageUrls: signal<ReadonlySet<string>>(new Set()),
    findOwner: jest.fn().mockResolvedValue(null),
    listItems: jest.fn().mockResolvedValue([]),
    isStored: jest.fn().mockResolvedValue(false),
    findItem: jest.fn().mockResolvedValue(null),
    findBody: jest.fn().mockResolvedValue(null),
    findArticle: jest.fn().mockResolvedValue(null),
    findImage: jest.fn().mockResolvedValue(null),
    putArticle: jest.fn().mockResolvedValue(undefined),
    wipe: jest.fn().mockResolvedValue(undefined),
  } satisfies Partial<OfflineLibrary>;
  return [{ provide: OfflineLibrary, useValue: library }];
}
