import { anEntry } from '../../../../testing/entry-testing';
import { EntryDto } from '../../models';
import { BlockCard, EntryKind, MagazineBlock } from './magazine-block';
import { FeaturePage, withFeature } from './magazine-feature';

const card = (over: Partial<EntryDto>): BlockCard => ({
  entry: anEntry({ title: 'A headline', imageUrl: 'https://i/a.jpg', ...over }),
  story: null,
});
const photo = card({ imageWidth: 1200, imageHeight: 800 });
const medium = card({ imageWidth: 780, imageHeight: 520 });
const thumbnail = card({ imageWidth: 90, imageHeight: 60 });

const laidOut = (...kinds: EntryKind[]): MagazineBlock[] =>
  kinds.map((kind) => ({ kind, ...thumbnail }) as MagazineBlock);
const thumbs = (count: number): MagazineBlock[] =>
  laidOut(...Array<EntryKind>(count).fill('thumb'));

const PAGES = Array.from({ length: 40 }, (_, page) => page);
const featured = (page: Omit<FeaturePage, 'page'>): EntryKind[][] =>
  PAGES.map((index) => withFeature({ page: index, ...page }));

const FIVE: EntryKind[] = ['thumb', 'split', 'thumb', 'split', 'thumb'];
const allOf = (one: BlockCard): BlockCard[] => FIVE.map(() => one);

describe('withFeature', () => {
  it('gives an entry that fills it the backdrop once none came for a while', () => {
    for (const kinds of featured({ kinds: FIVE, cards: allOf(photo), before: [] })) {
      expect(kinds.filter((kind) => kind === 'backdrop')).toHaveLength(1);
      expect(kinds).not.toContain('hero');
    }
  });

  it('gives a picture too small for the backdrop the hero', () => {
    for (const kinds of featured({ kinds: FIVE, cards: allOf(medium), before: [] })) {
      expect(kinds.filter((kind) => kind === 'hero')).toHaveLength(1);
      expect(kinds).not.toContain('backdrop');
    }
  });

  it('deals a hero while the last backdrop is still near', () => {
    const before = [...laidOut('backdrop'), ...thumbs(4)];
    for (const kinds of featured({ kinds: FIVE, cards: allOf(photo), before })) {
      expect(kinds).not.toContain('backdrop');
    }
    expect(featured({ kinds: FIVE, cards: allOf(photo), before }).flat()).toContain('hero');
  });

  it('leaves the page as it is right after a large card', () => {
    const before = [...laidOut('hero'), ...thumbs(2)];
    for (const kinds of featured({ kinds: FIVE, cards: allOf(medium), before })) {
      expect(kinds).toEqual(FIVE);
    }
  });

  it('leaves a page without a large picture as it is', () => {
    for (const kinds of featured({ kinds: FIVE, cards: allOf(thumbnail), before: [] })) {
      expect(kinds).toEqual(FIVE);
    }
  });

  it('turns the hero a page already has into the backdrop instead of adding one', () => {
    const kinds: EntryKind[] = ['thumb', 'hero', 'thumb', 'split', 'thumb'];
    for (const dealt of featured({ kinds, cards: allOf(photo), before: [] })) {
      expect(dealt).toEqual(['thumb', 'backdrop', 'thumb', 'split', 'thumb']);
    }
    for (const dealt of featured({ kinds, cards: allOf(medium), before: [] })) {
      expect(dealt).toEqual(kinds);
    }
  });

  it.each<EntryKind>(['link', 'media', 'quoting', 'thread'])(
    'keeps its distance from a %s share, and never takes its place',
    (share) => {
      const kinds: EntryKind[] = ['thumb', 'thumb', share, 'thumb', 'thumb', 'thumb'];
      const cards = kinds.map(() => photo);
      const positions = featured({ kinds, cards, before: [] }).map((dealt) =>
        dealt.indexOf('backdrop'),
      );
      expect(new Set(positions)).toEqual(new Set([0, 4]));
    },
  );

  it('keeps its distance from a tall card that ended the page before', () => {
    const before = laidOut('media');
    for (const [first] of featured({ kinds: FIVE, cards: allOf(photo), before })) {
      expect(first).toBe('thumb');
    }
  });

  it('adds no large card to a page the shares already fill', () => {
    const kinds: EntryKind[] = ['thumb', 'thumb', 'link', 'thumb', 'link', 'thumb'];
    for (const dealt of featured({ kinds, cards: kinds.map(() => photo), before: [] })) {
      expect(dealt).toEqual(kinds);
    }
  });

  it('leaves the last slot alone, where the next page may open on a tall card', () => {
    for (const dealt of featured({ kinds: FIVE, cards: allOf(photo), before: [] })) {
      expect(dealt.at(-1)).toBe('thumb');
    }
  });
});
