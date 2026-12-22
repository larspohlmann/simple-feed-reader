import { aLinkCard, anEntry, aStory } from '../../../../testing/entry-testing';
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

const link = (over: Partial<EntryDto> = {}): BlockCard =>
  card({ share: 'link', linkCards: [aLinkCard({ imageUrl: 'https://i/link.jpg' })], ...over });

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
    const before = [...laidOut('backdrop'), ...thumbs(2)];
    for (const kinds of featured({ kinds: FIVE, cards: allOf(photo), before })) {
      expect(kinds).not.toContain('backdrop');
    }
    const heroBefore = [...laidOut('backdrop'), ...thumbs(3)];
    expect(featured({ kinds: FIVE, cards: allOf(medium), before: heroBefore }).flat()).toContain(
      'hero',
    );
  });

  it('leaves the page as it is right after a large card', () => {
    const before = [...laidOut('hero'), ...thumbs(1)];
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

  it.each<EntryKind>(['media', 'quoting', 'thread'])(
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
    const kinds: EntryKind[] = ['thumb', 'thumb', 'media', 'thumb', 'media', 'thumb'];
    for (const dealt of featured({ kinds, cards: kinds.map(() => photo), before: [] })) {
      expect(dealt).toEqual(kinds);
    }
  });

  describe('link covers', () => {
    const kinds: EntryKind[] = ['thumb', 'link', 'thumb', 'thumb', 'thumb'];
    const cards = (shared: BlockCard): BlockCard[] =>
      kinds.map((kind) => (kind === 'link' ? shared : thumbnail));
    const COVERED: EntryKind[] = ['thumb', 'linkCover', 'thumb', 'thumb', 'thumb'];

    it('lets the picture of a shared link fill its card once none did for a while', () => {
      for (const dealt of featured({ kinds, cards: cards(link()), before: [] })) {
        expect(dealt).toEqual(COVERED);
      }
    });

    it.each<EntryKind>(['backdrop', 'linkCover'])('counts a %s before it', (kind) => {
      const before = [...laidOut(kind), ...thumbs(2)];
      for (const dealt of featured({ kinds, cards: cards(link()), before })) {
        expect(dealt).toEqual(kinds);
      }
    });

    it('takes no Trending story', () => {
      const story = { ...link(), story: aStory() };
      for (const dealt of featured({ kinds, cards: cards(story), before: [] })) {
        expect(dealt).toEqual(kinds);
      }
    });

    it('adds no backdrop beside a link', () => {
      const between: EntryKind[] = ['thumb', 'link', 'thumb', 'thumb'];
      for (const dealt of featured({
        kinds: between,
        cards: between.map(() => photo),
        before: [],
      })) {
        expect(dealt).toEqual(['thumb', 'linkCover', 'thumb', 'thumb']);
      }
    });

    it('takes a link on a page the shares already fill', () => {
      const full: EntryKind[] = ['link', 'link', 'link', 'link'];
      for (const dealt of featured({ kinds: full, cards: full.map(() => link()), before: [] })) {
        expect(dealt.filter((kind) => kind === 'linkCover')).toHaveLength(1);
        expect(dealt.at(-1)).toBe('link');
      }
    });

    it('never stands beside another large card', () => {
      const beside: EntryKind[] = ['link', 'thumb', 'thumb'];
      const before = [...thumbs(5), ...laidOut('hero')];
      for (const dealt of featured({
        kinds: beside,
        cards: [link(), thumbnail, thumbnail],
        before,
      })) {
        expect(dealt).toEqual(beside);
      }
    });

    it('takes turns with the backdrops of a page', () => {
      const mixed: EntryKind[] = ['link', 'thumb', 'thumb', 'thumb', 'thumb'];
      const both = featured({
        kinds: mixed,
        cards: [link(), photo, photo, photo, photo],
        before: [],
      });
      expect(both.flat()).toContain('linkCover');
      expect(both.flat()).toContain('backdrop');
    });
  });

  it('leaves the last slot alone, where the next page may open on a tall card', () => {
    for (const dealt of featured({ kinds: FIVE, cards: allOf(photo), before: [] })) {
      expect(dealt.at(-1)).toBe('thumb');
    }
  });
});
