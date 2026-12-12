import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineImage } from '../library/offline-records';
import { ConnectivityService } from '../connectivity.service';
import { StoredImages } from './stored-images.service';

const STORED = 'https://img.test/stored.jpg';
const OTHER = 'https://img.test/other.jpg';
const COPY = 'https://img.test/copy.jpg';

function anImage(url: string): OfflineImage {
  return {
    url,
    bytes: new TextEncoder().encode('jpeg').buffer,
    type: 'image/jpeg',
  };
}

describe('StoredImages', () => {
  let imageUrls: ReturnType<typeof signal<ReadonlySet<string>>>;
  let compressedImageUrls: ReturnType<typeof signal<ReadonlySet<string>>>;
  let offline: ReturnType<typeof signal<boolean>>;
  let unreachable: ReturnType<typeof signal<boolean>>;
  let findImage: jest.Mock<Promise<OfflineImage | null>, [string]>;
  let created: Blob[];
  let revoked: string[];
  let storedImages: StoredImages;
  const ready = signal(false);
  let ensureOpen: jest.Mock<Promise<void>, []>;

  beforeEach(() => {
    imageUrls = signal<ReadonlySet<string>>(new Set([STORED, OTHER]));
    compressedImageUrls = signal<ReadonlySet<string>>(new Set());
    offline = signal(false);
    unreachable = signal(false);
    findImage = jest.fn((url: string) => Promise.resolve(anImage(url)));
    ensureOpen = jest.fn(() => Promise.resolve());
    created = [];
    revoked = [];
    Object.assign(URL, {
      createObjectURL: jest.fn((blob: Blob) => {
        created.push(blob);
        return `blob:app/${created.length}`;
      }),
      revokeObjectURL: jest.fn((objectUrl: string) => revoked.push(objectUrl)),
    });
    TestBed.configureTestingModule({
      providers: [
        {
          provide: OfflineLibrary,
          useValue: { imageUrls, compressedImageUrls, findImage, ready, ensureOpen },
        },
        { provide: ConnectivityService, useValue: { offline, unreachable } },
      ],
    });
    storedImages = TestBed.inject(StoredImages);
  });

  it('opens the library at once, so its stored urls load on a cold start', () => {
    expect(ensureOpen).toHaveBeenCalledTimes(1);
    expect(storedImages.ready).toBe(ready);
  });

  it('knows a stored url at once and an unstored one as not stored', () => {
    expect(storedImages.isStored(STORED)).toBe(true);
    expect(storedImages.isStored('https://img.test/elsewhere.jpg')).toBe(false);
  });

  it('gives a stored image its bytes with their type', async () => {
    const bytes = await storedImages.findBytes(STORED);

    expect(bytes?.type).toBe('image/jpeg');
    await expect(bytes?.text()).resolves.toBe('jpeg');
  });

  it('has no bytes for an image the device does not hold', async () => {
    findImage.mockResolvedValue(null);

    await expect(storedImages.findBytes(STORED)).resolves.toBeNull();
  });

  it('makes one object URL per stored url, however often it is asked', async () => {
    const first = await storedImages.findObjectUrl(STORED);
    const again = await storedImages.findObjectUrl(STORED);

    expect(first).toBe('blob:app/1');
    expect(again).toBe(first);
    expect(created).toHaveLength(1);
  });

  it('makes no object URL for an unstored url', async () => {
    await expect(storedImages.findObjectUrl('https://img.test/elsewhere.jpg')).resolves.toBeNull();
    expect(findImage).not.toHaveBeenCalled();
  });

  it('revokes the object URL once its url leaves the library, and only that one', async () => {
    await storedImages.findObjectUrl(STORED);
    await storedImages.findObjectUrl(OTHER);

    imageUrls.set(new Set([OTHER]));
    TestBed.tick();
    await Promise.resolve();

    expect(revoked).toEqual(['blob:app/1']);
    expect(storedImages.isStored(STORED)).toBe(false);
  });

  it('makes a fresh object URL when a url is stored again after leaving', async () => {
    await storedImages.findObjectUrl(STORED);
    imageUrls.set(new Set());
    TestBed.tick();
    imageUrls.set(new Set([STORED]));
    TestBed.tick();

    await expect(storedImages.findObjectUrl(STORED)).resolves.toBe('blob:app/2');
  });

  it('keeps a newer object URL when an older lookup for the same url finds nothing', async () => {
    let answerFirstLookup: (image: OfflineImage | null) => void = () => undefined;
    findImage.mockImplementationOnce(() => new Promise((resolve) => (answerFirstLookup = resolve)));
    const firstLookup = storedImages.findObjectUrl(STORED);
    imageUrls.set(new Set());
    TestBed.tick();
    imageUrls.set(new Set([STORED]));
    TestBed.tick();
    const newer = await storedImages.findObjectUrl(STORED);

    answerFirstLookup(null);
    await firstLookup;

    await expect(storedImages.findObjectUrl(STORED)).resolves.toBe(newer);
    expect(created).toHaveLength(1);
  });

  describe('with a compressed copy stored', () => {
    beforeEach(() => {
      imageUrls.set(new Set([STORED, COPY]));
      compressedImageUrls.set(new Set([COPY]));
    });

    it('offers a compressed image only while the server cannot be reached', async () => {
      expect(storedImages.isStored(COPY)).toBe(false);
      await expect(storedImages.findObjectUrl(COPY)).resolves.toBeNull();

      unreachable.set(true);

      expect(storedImages.isStored(COPY)).toBe(true);
      await expect(storedImages.findObjectUrl(COPY)).resolves.toBe('blob:app/1');
    });

    it('offers the copy in Off when the server cannot be reached', () => {
      unreachable.set(true);

      expect(storedImages.isStored(COPY)).toBe(true);
    });

    it('withholds the copy in Off while the server answers', () => {
      expect(storedImages.isStored(COPY)).toBe(false);
    });

    it('offers the copy once Automatic has gone offline', () => {
      offline.set(true);
      unreachable.set(true);

      expect(storedImages.isStored(COPY)).toBe(true);
    });

    it('offers an original online and offline', () => {
      expect(storedImages.isStored(STORED)).toBe(true);
      unreachable.set(true);
      expect(storedImages.isStored(STORED)).toBe(true);
    });

    it('keeps its url set while online when a compressed url is added', () => {
      const urls = storedImages.urls();

      imageUrls.set(new Set([STORED, COPY, 'https://img.test/copy-2.jpg']));
      compressedImageUrls.set(new Set([COPY, 'https://img.test/copy-2.jpg']));

      expect(storedImages.urls()).toBe(urls);
    });

    it('keeps a compressed copy’s object URL when the app comes back online', async () => {
      unreachable.set(true);
      const objectUrl = await storedImages.findObjectUrl(COPY);

      unreachable.set(false);
      TestBed.tick();
      await Promise.resolve();

      expect(revoked).toEqual([]);
      unreachable.set(true);
      await expect(storedImages.findObjectUrl(COPY)).resolves.toBe(objectUrl);
    });

    it('names the object URL handed out for a copy, online or not', async () => {
      expect(storedImages.shownObjectUrl(COPY)).toBeNull();
      unreachable.set(true);
      const objectUrl = await storedImages.findObjectUrl(COPY);
      expect(storedImages.shownObjectUrl(COPY)).toBe(objectUrl);
      unreachable.set(false);
      expect(storedImages.shownObjectUrl(COPY)).toBe(objectUrl);
      expect(storedImages.shownObjectUrl('https://img.test/elsewhere.jpg')).toBeNull();
    });

    it('switches an open view to the copy when the app goes offline', () => {
      expect(storedImages.urls()).toEqual(new Set([STORED]));

      unreachable.set(true);

      expect(storedImages.urls()).toEqual(new Set([STORED, COPY]));
    });
  });
});
