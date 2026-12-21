import { fillsBackdrop } from './magazine-backdrop';
import { EntryDto } from '../../models';
import { SHORT_PLAYER_URL } from '../../../../testing/short-marking-testing';
import { anEntry, aStory } from '../../../../testing/entry-testing';
import { aThreadPost } from '../../../../testing/thread-testing';

const photo = (over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({ imageUrl: 'https://i/1.jpg', imageWidth: 1200, imageHeight: 800, ...over });
const fills = (over: Partial<EntryDto> = {}): boolean =>
  fillsBackdrop({ entry: photo(over), story: null });

describe('fillsBackdrop', () => {
  it('takes a large landscape photo under a short headline', () => {
    expect(fills()).toBe(true);
  });

  it.each<[string, Partial<EntryDto>]>([
    ['the narrowest width', { imageWidth: 800, imageHeight: 600 }],
    ['the widest shape', { imageWidth: 2000, imageHeight: 1000 }],
    ['a near-square shape', { imageWidth: 1000, imageHeight: 1040 }],
    ['the longest headline', { title: 'a'.repeat(90) }],
    [
      'a narrow lead image with a wide rendition',
      {
        imageWidth: 367,
        imageHeight: 245,
        imageRenditions: [{ url: 'https://i/1-1920.jpg', width: 1920 }],
      },
    ],
    ['empty lists of copies and sharers', { duplicates: [], foldedShares: [] }],
  ])('takes %s', (_case, over) => {
    expect(fills(over)).toBe(true);
  });

  it.each<[string, Partial<EntryDto>]>([
    ['no image', { imageUrl: null }],
    ['an image one pixel too narrow', { imageWidth: 799, imageHeight: 533 }],
    ['an unknown width', { imageWidth: null }],
    ['an unknown height', { imageHeight: null }],
    ['a portrait image', { imageWidth: 1200, imageHeight: 1600 }],
    ['a letterboxed portrait cover', { imageAspectRatio: 9 / 16 }],
    ['an image wider than 2:1', { imageWidth: 2100, imageHeight: 1000 }],
    ['an empty headline', { title: '' }],
    ['a headline of 91 characters', { title: 'a'.repeat(91) }],
    ['a social post', { titleDerived: true }],
    ['a share', { share: 'link' }],
    ['a feed copy of a social post', { canonicalItemId: 7 }],
    ['a community post', { community: { name: 'linux', url: 'https://lemmy.test/c/linux' } }],
    ['a Short', { shortPlayerUrl: SHORT_PLAYER_URL }],
    ['a thread', { thread: [aThreadPost()] }],
    ['a folded share', { foldedShares: [anEntry({ id: 2 })] }],
    ['a duplicate', { duplicates: [anEntry({ id: 2 })] }],
  ])('refuses %s', (_case, over) => {
    expect(fills(over)).toBe(false);
  });

  it('refuses a Trending story', () => {
    expect(fillsBackdrop({ entry: photo(), story: aStory() })).toBe(false);
  });

  it('does not change its answer when the entry state arrives', () => {
    expect(
      fills({
        score: 12,
        likeCount: 3,
        labels: [{ id: 1, name: 'Later', color: null, icon: null }],
        savedSearches: [{ id: 1, slug: 'harbour', term: 'harbour' }],
        social: { network: 'bluesky', isLiked: true, canLike: true, isOwn: false },
      }),
    ).toBe(true);
  });
});
