import { computed, signal } from '@angular/core';
import { StoredImages } from '../app/offline/images/stored-images.service';

/** A device library holding the given urls, each shown from its object URL. */
export function fakeStoredImages(objectUrls: Record<string, string> = {}) {
  const stored = signal<Record<string, string>>(objectUrls);
  const fake = {
    stored,
    urls: computed(() => new Set(Object.keys(stored()))),
    ready: signal(true),
    isStored: (url: string) => url in stored(),
    shownObjectUrl: (url: string) => stored()[url] ?? null,
    findObjectUrl: jest.fn((url: string) => Promise.resolve(stored()[url] ?? null)),
    findBytes: jest.fn((url: string) =>
      Promise.resolve(url in stored() ? new Blob([`bytes of ${url}`]) : null),
    ),
  };
  return {
    fake,
    provider: { provide: StoredImages, useValue: fake satisfies Partial<StoredImages> },
  };
}
