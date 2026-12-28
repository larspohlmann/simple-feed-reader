import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { aLinkCard, anEntry } from '../../../testing/entry-testing';
import { aThreadPost } from '../../../testing/thread-testing';
import { setVisibility } from '../../../testing/visibility-testing';
import {
  COVER_BOX_SIZES,
  FULL_COLUMN_SIZES,
  SPLIT_SIDE_IMAGE_SIZES,
} from '../list/rendition-sizes';
import { EntryDto } from '../models';
import { ReadingLayout, ReadingLayoutService } from '../reading-layout.service';
import { ListItem } from '../state/list-item';
import { NewPostsImages } from './new-posts-images.service';
import { NewPostsWatch } from './new-posts-watch.service';

const imageOf = (id: number) => `https://images.test/${id}.jpg`;
const withImage = (id: number) => anEntry({ id, imageUrl: imageOf(id) });

describe('NewPostsImages (#3328)', () => {
  const waitingRows = signal<ListItem[]>([]);
  const mode = signal<ReadingLayout>('magazine');
  let images: HTMLImageElement[];

  function offer(...rows: ListItem[]): void {
    waitingRows.set(rows);
    TestBed.tick();
  }

  const loadedUrls = () => images.map((image) => image.src);

  beforeEach(() => {
    setVisibility('visible');
    waitingRows.set([]);
    mode.set('magazine');
    images = [];
    jest.spyOn(window, 'Image').mockImplementation(() => {
      const image = document.createElement('img');
      images.push(image);
      return image;
    });
    TestBed.configureTestingModule({
      providers: [
        NewPostsImages,
        { provide: NewPostsWatch, useValue: { waitingRows } },
        { provide: ReadingLayoutService, useValue: { mode } },
      ],
    });
    TestBed.inject(NewPostsImages);
    TestBed.tick();
  });

  afterEach(() => {
    setVisibility('visible');
    jest.restoreAllMocks();
  });

  it('loads nothing while no post waits', () => {
    expect(images).toEqual([]);
  });

  it('loads the pictures of the waiting posts, without telling their hosts where from', () => {
    offer(withImage(9), anEntry({ id: 8, imageUrl: null }), withImage(7));

    expect(loadedUrls()).toEqual([imageOf(9), imageOf(7)]);
    expect(images[0].referrerPolicy).toBe('no-referrer');
  });

  it('stops at the first few', () => {
    offer(...[9, 8, 7, 6, 5, 4, 3, 2].map(withImage));

    expect(loadedUrls()).toEqual([9, 8, 7, 6, 5, 4].map(imageOf));
  });

  it('loads each picture once', () => {
    offer(withImage(9));
    offer(withImage(10), withImage(9));

    expect(loadedUrls()).toEqual([9, 10].map(imageOf));
  });

  it.each<[ReadingLayout, string[]]>([
    ['magazine', [FULL_COLUMN_SIZES, SPLIT_SIDE_IMAGE_SIZES]],
    ['list', [COVER_BOX_SIZES, COVER_BOX_SIZES]],
  ])('picks the widths the %s opens with', (layout, sizes) => {
    mode.set(layout);
    const imageRenditions = [
      { url: 'https://images.test/s.jpg', width: 200 },
      { url: 'https://images.test/l.jpg', width: 900 },
    ];
    offer({ ...withImage(9), imageRenditions }, { ...withImage(8), imageRenditions });

    expect(images.map((image) => image.sizes)).toEqual(sizes);
    expect(images[0].srcset).toBe('https://images.test/s.jpg 200w, https://images.test/l.jpg 900w');
  });

  describe('of a link share, whose card has a picture of its own (#3332)', () => {
    const CARD_IMAGE = 'https://news.test/card.jpg';
    const linkShare = (overrides: Partial<EntryDto> = {}) =>
      anEntry({
        id: 9,
        imageUrl: imageOf(9),
        share: 'link',
        linkCards: [aLinkCard({ imageUrl: CARD_IMAGE })],
        ...overrides,
      });

    it("loads the card's in the magazine, which shows no other", () => {
      offer(linkShare(), linkShare({ id: 8, imageUrl: null, thread: [aThreadPost()] }));

      expect(loadedUrls()).toEqual([CARD_IMAGE]);
    });

    it("loads the card's file alone, not a width of the post's own picture", () => {
      offer(linkShare({ imageRenditions: [{ url: imageOf(9), width: 900 }] }));

      expect(images[0].srcset).toBe('');
    });

    it('loads none for a card without one', () => {
      offer(linkShare({ linkCards: [aLinkCard({ imageUrl: null })] }));

      expect(images).toEqual([]);
    });

    it("loads the post's own in the list", () => {
      mode.set('list');
      offer(linkShare());

      expect(loadedUrls()).toEqual([imageOf(9)]);
    });

    it("loads the post's own while its card is not there yet, or when the post is no link share", () => {
      offer(
        linkShare({ linkCards: [] }),
        linkShare({ id: 8, imageUrl: imageOf(8), share: 'media' }),
      );

      expect(loadedUrls()).toEqual([9, 8].map(imageOf));
    });
  });

  it('waits until a hidden tab is back', () => {
    setVisibility('hidden');
    offer(withImage(9));
    expect(images).toEqual([]);

    setVisibility('visible');
    TestBed.tick();
    expect(loadedUrls()).toEqual([imageOf(9)]);
  });
});
