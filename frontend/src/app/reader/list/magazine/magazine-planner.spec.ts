import { planMagazine, templateFor } from './magazine-planner';
import { blockHeight, quotingHeight } from './magazine-block-height';
import { BLOCK_HEIGHT, MagazineBlock, TemplateKind } from './magazine-block';
import { FEATURED_PAGE_HEIGHT_CAP, PAGE_HEIGHT_CAP } from './magazine-page';
import { IMAGE_KINDS } from './magazine-slot-fit';
import { IMAGE_TEMPLATES } from './magazine-templates';
import { LinkCardDto } from '../../link-card/link-card';
import { EntryDto } from '../../models';
import { entryImage } from '../preview-image';
import {
  aLinkCard,
  aQuotedPost,
  anEntry,
  aStory,
  aStoryArticle,
} from '../../../../testing/entry-testing';

const NOW = '2026-07-29T12:00:00.000Z';
/** An ISO instant `hoursAgo` before NOW, for exercising the 24h activity window. */
const at = (hoursAgo: number): string =>
  new Date(Date.parse(NOW) - hoursAgo * 3600_000).toISOString();

const DEFAULT_SUMMARY = 'A snippet long enough to fill a quote slot when one is asked for.';

const entryAt = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    id,
    summary: DEFAULT_SUMMARY,
    // Mirrors `summary` unless the caller names its own excerpt: entryDek()
    // reads excerpt, and most fixtures here only ever set summary (#1100).
    excerpt: over.summary !== undefined ? (over.summary ?? '') : DEFAULT_SUMMARY,
    createdAt: NOW,
    ...over,
  });
const big = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  entryAt(id, { imageUrl: `https://i/${id}.jpg`, imageWidth: 780, imageHeight: 520, ...over });
const photo = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  big(id, { imageWidth: 1200, imageHeight: 800, ...over });
const portrait = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  entryAt(id, { imageUrl: `https://i/${id}.jpg`, imageWidth: 900, imageHeight: 1600, ...over });
// A wire-service entry: the feed ships only a tiny thumbnail but long copy.
const wire = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  entryAt(id, {
    imageUrl: `https://i/${id}.jpg`,
    imageWidth: 90,
    imageHeight: 90,
    imageRenditions: [],
    media: [],
    attachments: [],
    categories: [],
    summary: 'A wire-service summary long enough to fill a pull quote. '.repeat(8),
    ...over,
  });

// A WordPress feed's entry: one small square crop and a teaser too short for a pull quote.
const smallThumb = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  entryAt(id, {
    imageUrl: `https://i/${id}-202x202.jpg`,
    imageWidth: 202,
    imageHeight: 202,
    imageRenditions: [],
    summary: 'A teaser of about one and a half lines, the way a WordPress feed ships it. '.repeat(
      2,
    ),
    ...over,
  });

const LARGE_IMAGE_KINDS: string[] = ['hero', 'wide', 'split'];

const CARD = aLinkCard();
const linkShare = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  big(id, { titleDerived: true, share: 'link', linkCards: [CARD], ...over });
const mediaShare = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  big(id, { titleDerived: true, share: 'media', ...over });

const quoteShare = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  entryAt(id, { titleDerived: true, title: 'Look at this', share: 'quote', ...over });

const imageless = (id: number): EntryDto => entryAt(id, { summary: null });
const cycle = (index: number, makers: ((id: number) => EntryDto)[]): EntryDto =>
  makers[(index - 1) % makers.length](index);
const planned = (blocks: MagazineBlock[]): string[] =>
  blocks.map((block) => (block.kind === 'group' ? 'group' : `${block.kind}${block.entry.id}`));

const many = (count: number, make: (index: number) => EntryDto): EntryDto[] =>
  Array.from({ length: count }, (_, index) => make(index + 1));
const kinds = (bs: MagazineBlock[]) => bs.map((block) => block.kind);

const entryCount = (bs: MagazineBlock[]): number =>
  bs.reduce((count, block) => count + (block.kind === 'group' ? block.entries.length : 1), 0);

const trigramEntropy = (ks: string[]): number => {
  const counts = new Map<string, number>();
  for (let index = 0; index + 2 < ks.length; index++) {
    const trigram = ks.slice(index, index + 3).join('>');
    counts.set(trigram, (counts.get(trigram) ?? 0) + 1);
  }
  const total = [...counts.values()].reduce((sum, count) => sum + count, 0);
  return -[...counts.values()].reduce(
    (entropy, count) => entropy + (count / total) * Math.log2(count / total),
    0,
  );
};

describe('planMagazine', () => {
  it('emits every entry exactly once — nothing is ever hidden', () => {
    const entries = many(120, (index) => big(index, { subscriptionId: (index % 7) + 1 }));
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(entryCount(blocks)).toBe(120);
  });

  it('is prefix-stable when more entries arrive', () => {
    const entries = many(120, (index) => big(index, { subscriptionId: (index % 7) + 1 }));
    const first = planMagazine({ items: entries.slice(0, 60), grouping: true, complete: false });
    const second = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(second).slice(0, first.length)).toEqual(kinds(first));
  });

  it('preserves reverse-chronological order', () => {
    const entries = many(60, (index) => big(index, { subscriptionId: (index % 5) + 1 }));
    const ids = planMagazine({ items: entries, grouping: false, complete: true }).flatMap(
      (block) => (block.kind === 'group' ? block.entries.map((x) => x.id) : [block.entry.id]),
    );
    expect(ids).toEqual([...ids].sort((left, right) => left - right));
  });

  it('keeps 3-gram entropy above the boredom floor', () => {
    const entries = many(200, (index) => big(index, { subscriptionId: (index % 9) + 1 }));
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(trigramEntropy(kinds(blocks))).toBeGreaterThan(4);
  });

  it('never opens the list with a group digest', () => {
    // A leading minority-source run would otherwise be grouped into the first
    // block; a wall of headlines is a weak start.
    const entries = [
      ...many(8, (index) => big(index, { subscriptionId: 1, source: 'Burst' })),
      ...many(40, (index) => big(100 + index, { subscriptionId: (index % 6) + 2 })),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(blocks[0].kind).not.toBe('group');
  });

  it('never stacks a portrait image above the text — no hero or wide', () => {
    // A portrait image belongs beside the text (split), not above it: a tall
    // image in a hero slot would own most of the screen.
    const entries = many(80, (index) => portrait(index, { subscriptionId: (index % 6) + 1 }));
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('hero');
    expect(kinds(blocks)).not.toContain('backdrop');
    expect(kinds(blocks)).not.toContain('wide');
    // The image survives — it lands on an image-beside block, not a text block.
    expect(kinds(blocks)).toContain('split');
    expect(entryCount(blocks)).toBe(80);
  });

  it('never plans a letterboxed portrait cover into a hero or wide, however large its file', () => {
    const entries = many(80, (index) =>
      photo(index, { imageAspectRatio: 9 / 16, subscriptionId: (index % 6) + 1 }),
    );
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('hero');
    expect(kinds(blocks)).not.toContain('backdrop');
    expect(kinds(blocks)).not.toContain('wide');
    expect(kinds(blocks)).toContain('split');
    expect(entryCount(blocks)).toBe(80);
  });

  it('pulls the next landscape entry into a hero slot past a letterboxed portrait', () => {
    const plain = many(20, (index) => big(index, { subscriptionId: (index % 6) + 1 }));
    const plan = (entries: EntryDto[]) =>
      planMagazine({ items: entries, grouping: false, complete: true }).filter(
        (block): block is Exclude<MagazineBlock, { kind: 'group' }> => block.kind !== 'group',
      );
    // The second page opens on the hero its template plans.
    const heroAt = templateFor(0, IMAGE_TEMPLATES).length;
    const portraitId = plan(plain)[heroAt].entry.id;

    const blocks = plan(
      plain.map((entry) => ({
        ...entry,
        imageAspectRatio: entry.id === portraitId ? 9 / 16 : null,
      })),
    );

    const hero = blocks[heroAt];
    expect(hero.kind).toBe('hero');
    expect(hero.entry.id).not.toBe(portraitId);
    expect(['split', 'thumb']).toContain(
      blocks.find((block) => block.entry.id === portraitId)?.kind,
    );
  });

  it('sizes a narrow lead image by its rendition ladder, so it can fill a hero or wide slot', () => {
    // factmag: the lead image is a 367px inline img, but its srcset reaches 1920px.
    const factmag = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
      entryAt(id, {
        imageUrl: `https://i/${id}-367x245.jpg`,
        imageWidth: 367,
        imageHeight: 245,
        imageRenditions: [
          { url: `https://i/${id}-768x512.jpg`, width: 768 },
          { url: `https://i/${id}-1920x1280.jpg`, width: 1920 },
        ],
        subscriptionId: (id % 6) + 1,
        ...over,
      });
    const withLadder = kinds(
      planMagazine({ items: many(80, factmag), grouping: true, complete: true }),
    );
    const withoutLadder = kinds(
      planMagazine({
        items: many(80, (index) => factmag(index, { imageRenditions: [] })),
        grouping: true,
        complete: true,
      }),
    );

    expect(withLadder.some((kind) => ['hero', 'backdrop', 'wide'].includes(kind))).toBe(true);
    expect(withoutLadder).not.toContain('hero');
    expect(withoutLadder).not.toContain('wide');
  });

  it('keeps a portrait lead image out of a hero slot, however wide its ladder', () => {
    const entries = many(80, (index) =>
      portrait(index, {
        imageWidth: 300,
        imageHeight: 533,
        imageRenditions: [{ url: `https://i/${index}-1800.jpg`, width: 1800 }],
        subscriptionId: (index % 6) + 1,
      }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(ks).not.toContain('hero');
    expect(ks).not.toContain('backdrop');
    expect(ks).not.toContain('wide');
    expect(ks).toContain('split');
  });

  describe('backdrops', () => {
    const entriesOf = (make: typeof big, over: Partial<EntryDto> = {}, count = 300): EntryDto[] =>
      many(count, (index) => make(index, { subscriptionId: (index % 7) + 1, ...over }));
    const dealtKinds = (entries: EntryDto[]): string[] =>
      kinds(planMagazine({ items: entries, grouping: true, complete: true }));

    /** A list like All items: a share in every six entries, a large photo in every three. */
    const mixed = many(600, (index) =>
      cycle(index, [linkShare, imageless, photo, smallThumb, big, photo]),
    ).map((entry, index) => ({ ...entry, subscriptionId: (index % 7) + 1 }));

    it('shows a large card often in a list full of shares and small pictures', () => {
      const dealt = dealtKinds(mixed);
      const backdrops = dealt.filter((kind) => kind === 'backdrop').length;
      const heroes = dealt.filter((kind) => kind === 'hero').length;

      expect(dealt.length / backdrops).toBeLessThan(25);
      expect(dealt.length / (backdrops + heroes)).toBeLessThan(13);
    });

    it('deals backdrops and heroes both, and never two large cards in a row', () => {
      const dealt = dealtKinds(entriesOf(photo, {}, 1500));
      const isLarge = (kind: string): boolean => ['hero', 'backdrop', 'linkCover'].includes(kind);

      expect(dealt.filter((kind) => kind === 'hero').length).toBeGreaterThan(50);
      expect(dealt.filter((kind) => kind === 'backdrop').length).toBeGreaterThan(50);
      expect(dealt.some((kind, index) => isLarge(kind) && isLarge(dealt[index + 1]))).toBe(false);
    });

    it('is no taller than the hero it replaces, so a page keeps its height cap', () => {
      expect(BLOCK_HEIGHT.backdrop).toBeLessThanOrEqual(BLOCK_HEIGHT.hero);
    });

    it('keeps its backdrops as more entries load', () => {
      const entries = entriesOf(photo);
      const first = planMagazine({ items: entries.slice(0, 60), grouping: true, complete: false });
      const full = planMagazine({ items: entries, grouping: true, complete: true });

      expect(kinds(first)).toContain('backdrop');
      expect(planned(full).slice(0, first.length)).toEqual(planned(first));
    });

    it('keeps its large cards as a list with shares and a collapsing run grows', () => {
      const run = many(12, (index) =>
        photo(1000 + index, { subscriptionId: index === 9 ? 3 : 99 }),
      );
      const entries = [...mixed.slice(0, 50), ...run, ...mixed.slice(50, 200)];
      const plan = (count: number): MagazineBlock[] =>
        planMagazine({
          items: entries.slice(0, count),
          grouping: true,
          complete: count === entries.length,
        });
      const full = planned(plan(entries.length));

      expect(kinds(plan(entries.length))).toContain('group');
      for (let count = 10; count < entries.length; count += 7) {
        const partial = planned(plan(count));
        expect(full.slice(0, partial.length)).toEqual(partial);
      }
    });

    it('never deals a backdrop to an entry that cannot fill one', () => {
      const dealt = dealtKinds(entriesOf(photo, { title: 'a'.repeat(91) }));

      expect(dealt).toContain('hero');
      expect(dealt).not.toContain('backdrop');
    });
  });

  it('renders a text-forward rhythm for an image-poor, text-rich view', () => {
    // A wire service ships only tiny thumbnails and long copy. The image family
    // would collapse every large slot to one `thumb` — a uniform wall — so the
    // planner switches to the text family: pull-quotes and headline bands, with
    // the small thumbnail as an accent, never the whole page.
    const entries = many(80, (index) => wire(index, { subscriptionId: (index % 6) + 1 }));
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(ks).not.toContain('hero');
    expect(ks).not.toContain('wide');
    expect(ks).not.toContain('split');
    expect(ks).toContain('quote');
    expect(ks).toContain('kicker');
    const thumbShare = ks.filter((kind) => kind === 'thumb').length / ks.length;
    expect(thumbShare).toBeLessThan(0.6);
    expect(trigramEntropy(ks)).toBeGreaterThan(4);
  });

  it('keeps the image family for an image-poor but text-poor view, surfacing what images exist', () => {
    // A dev blog: short posts, most with no image, a quarter carrying a large
    // one. Image-poor rules out the image-rich path, but text-poor rules out the
    // text family too — its pull-quotes would demote to headlines and its
    // headline slots would HIDE the images that do exist. The image family's
    // adaptive fillers surface them instead.
    const entries = many(80, (index) =>
      index % 4 === 0
        ? big(index, { subscriptionId: (index % 6) + 1 })
        : entryAt(index, { subscriptionId: (index % 6) + 1 }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(
      ks.some((kind) => kind === 'hero' || kind === 'wide' || kind === 'split' || kind === 'thumb'),
    ).toBe(true);
  });

  it('leads with a nearby image when the newest entries have none', () => {
    // The three newest posts are image-less; the fourth carries a photo. The
    // reader should land on that photo, and nothing is lost.
    const entries = [entryAt(1), entryAt(2), entryAt(3), big(4), big(5), big(6), big(7), big(8)];
    const blocks = planMagazine({ items: entries, grouping: false, complete: true });
    const first = blocks[0];
    expect(first.kind).not.toBe('group');
    expect(first.kind === 'group' ? null : first.entry.id).toBe(4);
    expect(LARGE_IMAGE_KINDS).toContain(first.kind);
    expect(entryCount(blocks)).toBe(8);
  });

  it('is prefix-stable when the opener leads with a pulled-up image', () => {
    // The lead-image reorder reads only the fixed head, so a partial first
    // render and the full one pull the same entry up and share a prefix.
    const entries = [entryAt(1), entryAt(2), ...many(118, (index) => big(200 + index))];
    const first = planMagazine({ items: entries.slice(0, 60), grouping: true, complete: false });
    const full = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(full).slice(0, first.length)).toEqual(kinds(first));
  });

  it('keeps the chronological head when no image is within reach of the start', () => {
    // Seven image-less posts, then images — the first image is past the reach,
    // so the list opens in order rather than yanking a distant photo up.
    const entries = [
      ...many(7, (index) => entryAt(index)),
      ...many(20, (index) => big(100 + index)),
    ];
    const blocks = planMagazine({ items: entries, grouping: false, complete: true });
    const first = blocks[0];
    expect(first.kind === 'group' ? null : first.entry.id).toBe(1);
  });

  it('emits no image block when no entry has an image', () => {
    const entries = many(80, (index) => entryAt(index, { subscriptionId: (index % 6) + 1 }));
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('hero');
    expect(kinds(blocks)).not.toContain('wide');
    expect(kinds(blocks)).not.toContain('split');
    expect(kinds(blocks)).not.toContain('thumb');
  });

  it('does not collapse when the leading window is effectively single-source', () => {
    // Fewer than MIN_VIEW_SOURCES distinct sources in the leading window ->
    // collapse is disabled entirely, so a mono view renders flat and smooth.
    const entries = many(40, (index) => big(index, { subscriptionId: 1 }));
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('group');
    expect(entryCount(blocks)).toBe(40);
  });

  it('names a group after its feed, not the poster of its first entry', () => {
    const entries = [
      ...many(30, (index) => big(index, { subscriptionId: (index % 6) + 2 })),
      ...many(8, (index) =>
        big(100 + index, {
          subscriptionId: 1,
          source: '@alice.bsky.social',
          poster: { name: `Reposted ${index}`, url: null, imageUrl: null },
        }),
      ),
      ...many(30, (index) => big(200 + index, { subscriptionId: (index % 6) + 2 })),
    ];
    const group = planMagazine({ items: entries, grouping: true, complete: true }).find(
      (block) => block.kind === 'group',
    );

    expect(group!.kind === 'group' && group!.source).toBe('@alice.bsky.social');
  });

  describe('an aggregated feed (home timeline, list, custom feed)', () => {
    const HOME = 1;
    const withRunOf = (subscriptionId: number): EntryDto[] => [
      ...many(30, (index) => big(index, { subscriptionId: (index % 6) + 2 })),
      ...many(8, (index) => big(100 + index, { subscriptionId })),
      ...many(30, (index) => big(200 + index, { subscriptionId: (index % 6) + 2 })),
    ];

    it('never collapses into a group widget', () => {
      const blocks = planMagazine({
        items: withRunOf(HOME),
        grouping: true,
        complete: true,
        uncollapsibleSources: new Set([HOME]),
      });

      expect(kinds(blocks)).not.toContain('group');
      expect(entryCount(blocks)).toBe(68);
    });

    it('leaves a profile feed run to collapse as before', () => {
      const PROFILE = 9;
      const blocks = planMagazine({
        items: withRunOf(PROFILE),
        grouping: true,
        complete: true,
        uncollapsibleSources: new Set([HOME]),
      });

      expect(kinds(blocks)).toContain('group');
    });
  });

  it('collapses a qualifying run into a featured lead plus a tail-owning widget', () => {
    const entries = [
      ...many(30, (index) => big(index, { subscriptionId: (index % 6) + 2 })),
      ...many(8, (index) => big(100 + index, { subscriptionId: 1, source: 'Burst' })),
      ...many(30, (index) => big(200 + index, { subscriptionId: (index % 6) + 2 })),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    const group = blocks.find((block) => block.kind === 'group');
    expect(group).toBeDefined();
    // Widget owns the whole tail: run of 8, minus 3 featured, = 5 entries.
    expect(group!.kind === 'group' && group!.entries.length).toBe(5);
    expect(group!.kind === 'group' && group!.previewCount).toBe(4);
    // The 3 newest of the run led as normal blocks, before the widget.
    const groupIndex = blocks.indexOf(group!);
    const featured = blocks
      .slice(0, groupIndex)
      .filter((block) => block.kind !== 'group' && block.entry.source === 'Burst');
    expect(featured.length).toBe(3);
    expect(entryCount(blocks)).toBe(68);
  });

  it('holds back a partial trailing page while more can load', () => {
    const entries = many(20, (index) => big(index, { subscriptionId: (index % 5) + 1 }));
    const held = planMagazine({ items: entries, grouping: true, complete: false });
    const done = planMagazine({ items: entries, grouping: true, complete: true });
    expect(held.length).toBeLessThanOrEqual(done.length);
    expect(entryCount(done)).toBe(20);
  });

  it('is prefix-stable when a front-loaded source collapses', () => {
    // 30 of source 1 up front (a collapsing run), then 90 mixed. The collapse
    // resolves identically in the partial prefix and the full render.
    const entries = [
      ...many(30, (index) => big(index, { subscriptionId: 1, source: 'Burst' })),
      ...many(90, (index) => big(100 + index, { subscriptionId: (index % 6) + 2 })),
    ];
    const first = planMagazine({ items: entries.slice(0, 60), grouping: true, complete: false });
    const full = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(full).slice(0, first.length)).toEqual(kinds(first));
  });

  it('never fills a wide or split block for image-less entries', () => {
    const entries = many(40, (index) => entryAt(index, { subscriptionId: (index % 6) + 1 }));
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('wide');
    expect(kinds(blocks)).not.toContain('split');
  });

  it('bounds the LOOK_AHEAD reorder to a single swap without losing entries', () => {
    // Entry 1 has no image (can't fill the tallest slot); entry 3 does and is
    // within LOOK_AHEAD (2), so the reorder should pull it forward while
    // everything else stays in place — and no entry is lost or duplicated.
    const lookAhead = 2;
    const entries = [entryAt(1), big(2), big(3), big(4), big(5)];
    const blocks = planMagazine({ items: entries, grouping: false, complete: true });
    const ids = blocks.flatMap((block) =>
      block.kind === 'group' ? block.entries.map((x) => x.id) : [block.entry.id],
    );
    expect([...ids].sort((left, right) => left - right)).toEqual([1, 2, 3, 4, 5]);
    ids.forEach((id, position) => {
      expect(Math.abs(id - 1 - position)).toBeLessThanOrEqual(lookAhead);
    });
  });

  it('collapses a dominant source while the view stays mixed', () => {
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(12, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      ...many(6, (index) =>
        big(200 + index, { subscriptionId: index + 2, source: `s${index + 2}` }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    const group = blocks.find((block) => block.kind === 'group');
    expect(group).toBeDefined();
    expect(group!.kind === 'group' && group!.entries.length).toBe(9); // 12 - 3 featured
    expect(group!.kind === 'group' && group!.previewCount).toBe(4);
    expect(entryCount(blocks)).toBe(24);
  });

  it('does not collapse a two-source view', () => {
    // Only two sources active -> collapsing one surfaces just the other, which
    // isn't enough to be worth it. The gate needs >= MIN_VIEW_SOURCES.
    const entries = [
      ...many(10, (index) => big(index, { subscriptionId: 1, source: 'A' })),
      ...many(10, (index) => big(100 + index, { subscriptionId: 2, source: 'B' })),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('group');
    expect(entryCount(blocks)).toBe(20);
  });

  it('merges two same-source segments across a single foreign post', () => {
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(6, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      big(150, { subscriptionId: 9, source: 'Interloper' }),
      ...many(6, (index) => big(160 + index, { subscriptionId: 1, source: 'Dom' })),
      ...many(8, (index) =>
        big(200 + index, { subscriptionId: index + 2, source: `s${index + 2}` }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    const group = blocks.find((block) => block.kind === 'group');
    expect(group).toBeDefined();
    // Both 6-entry segments merge into one run of 12, minus 3 featured = 9.
    expect(group!.kind === 'group' && group!.entries.length).toBe(9);
    // The bridged foreign post is surfaced as its own block AFTER the widget.
    const groupIndex = blocks.indexOf(group!);
    const surfaced = blocks
      .slice(groupIndex + 1)
      .find((block) => block.kind !== 'group' && block.entry.id === 150);
    expect(surfaced).toBeDefined();
    expect(entryCount(blocks)).toBe(27);
  });

  it('does not merge across a gap of two foreign posts', () => {
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(8, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      big(150, { subscriptionId: 9, source: 'A' }),
      big(151, { subscriptionId: 10, source: 'B' }),
      ...many(8, (index) =>
        big(200 + index, { subscriptionId: index + 2, source: `s${index + 2}` }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    const group = blocks.find((block) => block.kind === 'group');
    expect(group).toBeDefined();
    // Run stops at the 2-post gap: 8 - 3 featured = 5, NOT merged past it.
    expect(group!.kind === 'group' && group!.entries.length).toBe(5);
    expect(entryCount(blocks)).toBe(24);
  });

  it('re-features each separate run of the same source', () => {
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(8, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      big(150, { subscriptionId: 9, source: 'A' }),
      big(151, { subscriptionId: 10, source: 'B' }),
      big(152, { subscriptionId: 11, source: 'C' }),
      ...many(8, (index) => big(160 + index, { subscriptionId: 1, source: 'Dom' })),
      ...many(6, (index) =>
        big(200 + index, { subscriptionId: index + 2, source: `s${index + 2}` }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    const groups = blocks.filter((block) => block.kind === 'group');
    expect(groups.length).toBe(2);
    // 6 + 8 + 3 (A/B/C) + 8 + 6 = 31 entries, all surfaced exactly once.
    expect(entryCount(blocks)).toBe(31);
  });

  it('holds a run back only until its own tail is loaded', () => {
    // The run reaches the loaded boundary, so its membership might still grow ->
    // defer. Once complete, it collapses.
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(8, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
    ];
    const held = planMagazine({ items: entries, grouping: true, complete: false });
    const done = planMagazine({ items: entries, grouping: true, complete: true });
    expect(held.some((block) => block.kind === 'group')).toBe(false);
    expect(done.some((block) => block.kind === 'group')).toBe(true);
  });

  it('collapses a terminated run even before the feed is complete', () => {
    // A foreign entry after the run proves it terminated, so it can collapse in a
    // partial render — no need to wait for completion.
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(8, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      big(200, { subscriptionId: 3, source: 's3' }),
      big(201, { subscriptionId: 4, source: 's4' }),
    ];
    const held = planMagazine({ items: entries, grouping: true, complete: false });
    expect(held.some((block) => block.kind === 'group')).toBe(true);
  });

  it('is prefix-stable when a collapsing run’s page grows', () => {
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(12, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      ...many(102, (index) => big(200 + index, { subscriptionId: (index % 6) + 2 })),
    ];
    const first = planMagazine({ items: entries.slice(0, 60), grouping: true, complete: false });
    const full = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(full).slice(0, first.length)).toEqual(kinds(first));
  });

  it('emits every entry exactly once even when runs collapse and bridge', () => {
    const entries = [
      ...many(6, (index) => big(index, { subscriptionId: index + 2, source: `s${index + 2}` })),
      ...many(5, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      big(150, { subscriptionId: 9, source: 'X' }),
      ...many(5, (index) => big(160 + index, { subscriptionId: 1, source: 'Dom' })),
      ...many(8, (index) => big(200 + index, { subscriptionId: (index % 6) + 2 })),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    // 6 + 5 + 1 (bridged X) + 5 + 8 = 25 entries, all surfaced exactly once.
    expect(entryCount(blocks)).toBe(25);
  });

  it('is prefix-stable when a long run straddles the load boundary', () => {
    // The run's head is loaded but its tail is not, so its membership could still
    // grow -> the partial render defers it while the full render collapses it. The
    // page ending at the run head must be identical in both.
    const entries = [
      ...many(12, (index) => big(index, { subscriptionId: (index % 6) + 2 })),
      ...many(8, (index) => big(100 + index, { subscriptionId: 1, source: 'Dom' })),
      ...many(12, (index) => big(200 + index, { subscriptionId: 2, source: 'Solo' })),
    ];
    const partial = planMagazine({
      items: entries.slice(0, 20),
      grouping: true,
      complete: false,
    });
    const full = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(full).slice(0, partial.length)).toEqual(kinds(partial));
  });

  it('collapses when a third source is active within 24h, though the newest entries are two bursts', () => {
    // The tag-27 shape: 14 of source A then 12 of source B fill the leading
    // entries, but three more sources posted within the last day. Time-based
    // diversity sees them; the old leading-count gate did not.
    const entries = [
      ...many(14, (index) => big(index, { subscriptionId: 1, source: 'A', publishedAt: at(1) })),
      ...many(12, (index) =>
        big(100 + index, { subscriptionId: 2, source: 'B', publishedAt: at(2) }),
      ),
      ...many(3, (index) =>
        big(200 + index, {
          subscriptionId: index + 2,
          source: `c${index + 2}`,
          publishedAt: at(10),
        }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    // Both bursts collapse into their own widgets.
    expect(blocks.filter((block) => block.kind === 'group').length).toBe(2);
  });

  it('stays flat when the only other sources fall outside the 24h window', () => {
    // Two sources burst recently; every other source last posted days ago. Stale
    // sources aren't "recent other content", so the view isn't diverse enough.
    const entries = [
      ...many(14, (index) => big(index, { subscriptionId: 1, source: 'A', publishedAt: at(1) })),
      ...many(12, (index) =>
        big(100 + index, { subscriptionId: 2, source: 'B', publishedAt: at(3) }),
      ),
      ...many(5, (index) =>
        big(200 + index, {
          subscriptionId: index + 2,
          source: `c${index + 2}`,
          publishedAt: at(50),
        }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(blocks)).not.toContain('group');
  });

  it('measures the 24h window from the newest entry, not the wall clock', () => {
    // The whole tag is days old, but its most recent 24h of activity decides
    // diversity: three sources active within a day of the newest entry -> group.
    const entries = [
      ...many(10, (index) => big(index, { subscriptionId: 1, source: 'A', publishedAt: at(72) })),
      big(100, { subscriptionId: 2, source: 'B', publishedAt: at(80) }),
      big(101, { subscriptionId: 3, source: 'C', publishedAt: at(90) }),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(blocks.some((block) => block.kind === 'group')).toBe(true);
  });

  it('judges the collapse gate from the first entry, so a newer page appended oldest first keeps it', () => {
    const firstPage = [
      ...many(12, (index) =>
        big(index, { subscriptionId: (index % 3) + 2, publishedAt: at(100 - index) }),
      ),
      ...many(8, (index) =>
        big(100 + index, { subscriptionId: 1, source: 'Burst', publishedAt: at(88 - index) }),
      ),
      ...many(12, (index) =>
        big(200 + index, { subscriptionId: (index % 3) + 2, publishedAt: at(80 - index) }),
      ),
    ];
    const newerPage = many(30, (index) =>
      big(300 + index, { subscriptionId: 9, source: 'Late', publishedAt: at(30 - index) }),
    );

    const burstGroup = (blocks: MagazineBlock[]) =>
      blocks.find(
        (block) =>
          block.kind === 'group' && block.entries.some((entry) => entry.source === 'Burst'),
      );

    const before = planMagazine({ items: firstPage, grouping: true, complete: true });
    const after = planMagazine({
      items: [...firstPage, ...newerPage],
      grouping: true,
      complete: true,
    });

    expect(burstGroup(before)).toBeDefined();
    expect(burstGroup(after)).toBeDefined();
    expect(kinds(after).slice(0, before.length)).toEqual(kinds(before));
  });

  it('skips an unparseable-date first entry when anchoring the collapse window', () => {
    const entries = [
      big(0, { subscriptionId: 5, source: 'Undated', publishedAt: 'not-a-date' }),
      ...many(12, (index) => big(index, { subscriptionId: (index % 3) + 2, publishedAt: at(10) })),
      ...many(8, (index) =>
        big(100 + index, { subscriptionId: 1, source: 'Burst', publishedAt: at(8) }),
      ),
    ];
    const blocks = planMagazine({ items: entries, grouping: true, complete: true });
    expect(blocks.some((block) => block.kind === 'group')).toBe(true);
  });

  it('never plans an entry with an image into a text block in the image family', () => {
    const entries = many(15, (index) =>
      entryAt(index, {
        imageUrl: `https://i/${index}.jpg`,
        imageWidth: 480,
        imageHeight: 360,
        summary: null,
        imageAspectRatio: index === 11 ? 9 / 16 : null,
      }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: false, complete: true }));
    expect(ks.every((kind) => IMAGE_KINDS.includes(kind as TemplateKind))).toBe(true);
  });

  it('promotes a text slot to the tallest image block no taller than the slot', () => {
    // Page 2 is IMAGE_TEMPLATES[11]: hero, thumb, split, thumb, quote, kicker.
    const entries = many(17, (index) =>
      big(index, { summary: 'A summary long enough to fill a pull quote. '.repeat(8) }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: false, complete: true }));
    expect(ks[15]).toBe('split');
    expect(ks[16]).toBe('thumb');
  });

  describe('a small-thumbnail feed', () => {
    const blocks = planMagazine({
      items: many(100, smallThumb),
      grouping: false,
      complete: true,
    });
    const pages: MagazineBlock[][] = [];
    for (let start = 0, page = 0; start < blocks.length; page++) {
      const size = templateFor(page, IMAGE_TEMPLATES).length;
      if (start + size <= blocks.length) pages.push(blocks.slice(start, start + size));
      start += size;
    }

    it('shows a large image block on every page', () => {
      for (const page of pages) {
        expect(kinds(page).some((kind) => LARGE_IMAGE_KINDS.includes(kind))).toBe(true);
      }
    });

    it('varies its block sequence', () => {
      expect(trigramEntropy(kinds(blocks))).toBeGreaterThan(4);
    });

    it('places split pictures on both sides', () => {
      const sides = blocks.flatMap((block) => (block.kind === 'split' ? [block.imageSide] : []));
      expect(sides).toContain('left');
      expect(sides).toContain('right');
    });

    it('lays the same template out differently on a later page', () => {
      expect(kinds(pages[12])).not.toEqual(kinds(pages[0]));
    });
  });

  it('lifts a page that mixes thumbnails with text blocks but shows no large image', () => {
    const entries = many(6, (index) => (index === 3 ? entryAt(index) : smallThumb(index)));
    const ks = kinds(planMagazine({ items: entries, grouping: false, complete: true }));
    expect(ks[2]).toBe('kicker');
    expect(ks.some((kind) => LARGE_IMAGE_KINDS.includes(kind))).toBe(true);
  });

  it('keeps a small portrait picture out of a lifted hero or wide', () => {
    const entries = many(11, (index) => smallThumb(index, { imageHeight: 360 }));
    const ks = kinds(planMagazine({ items: entries, grouping: false, complete: true }));
    expect(ks[0]).toBe('split');
    expect(ks[6]).toBe('split');
  });

  it('lifts only as far as the page height cap allows', () => {
    // Page 1 asks for a hero beside a pinned media share: the budget pass steps it down to split.
    const entries = many(11, (index) => (index === 8 ? mediaShare(index) : smallThumb(index)));
    const ks = kinds(planMagazine({ items: entries, grouping: false, complete: true }));
    expect(ks.slice(6, 8)).toEqual(['split', 'media']);
  });

  it('never lifts a text-family page to a larger image block', () => {
    const ks = kinds(planMagazine({ items: many(18, wire), grouping: false, complete: true }));
    expect(ks.filter((kind) => LARGE_IMAGE_KINDS.includes(kind))).toEqual([]);
  });

  it('is prefix-stable for a small-thumbnail feed', () => {
    const entries = many(40, smallThumb);
    const full = planned(planMagazine({ items: entries, grouping: false, complete: true }));
    const partial = planned(
      planMagazine({ items: entries.slice(0, 23), grouping: false, complete: false }),
    );
    expect(full.slice(0, partial.length)).toEqual(partial);
  });

  it('shows a real picture in the text family rather than a text block', () => {
    const summary = 'A long text-forward summary that fills a pull quote. '.repeat(8);
    const entries = many(80, (index) =>
      index % 8 === 0 ? big(index, { summary }) : entryAt(index, { summary }),
    );
    const blocks = planMagazine({ items: entries, grouping: false, complete: true });
    const pictureKinds = blocks
      .filter((block) => block.kind !== 'group' && block.entry.imageUrl !== null)
      .map((block) => block.kind);
    expect(pictureKinds).toHaveLength(10);
    expect(pictureKinds.every((kind) => IMAGE_KINDS.includes(kind as TemplateKind))).toBe(true);
    expect(kinds(blocks)).toContain('quote');
  });

  it('keeps the dek for an image-less entry with a summary — never a bare compact (image family)', () => {
    // A dev/link blog: a quarter of posts carry a large image (which holds the
    // IMAGE family), the rest are image-less but have a summary. The image-less
    // ones must not ride the image ladder down to a title-only `compact`, dropping
    // their dek; they settle on `kicker`, which renders the summary.
    const entries = many(80, (index) =>
      index % 4 === 0
        ? big(index, { subscriptionId: (index % 6) + 1 })
        : entryAt(index, { subscriptionId: (index % 6) + 1 }),
    );
    const blocks = planMagazine({ items: entries, grouping: false, complete: true });
    const imagelessKinds = blocks
      .filter((block) => block.kind !== 'group' && entryImage(block.entry) === null)
      .map((block) => block.kind);
    expect(imagelessKinds.length).toBeGreaterThan(0);
    expect(imagelessKinds).not.toContain('compact');
  });

  it('lays out a short-summary, image-less feed with text-forward blocks that keep the dek', () => {
    // The utopia.de shape: every item ships a short plain-text description
    // (~150 chars, below the 300-char quote bar) and no image. It is neither
    // image-rich nor text-rich, so the old gate pushed it into the IMAGE family,
    // where every slot collapsed to a dek-less `compact`. It must use the text
    // family and show its deks.
    const summary =
      'A short plain-text feed description, the kind a wire RSS item ships in its body.';
    const entries = many(80, (index) =>
      entryAt(index, { subscriptionId: (index % 6) + 1, summary }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(ks).not.toContain('hero');
    expect(ks).not.toContain('wide');
    expect(ks).not.toContain('split');
    expect(ks).not.toContain('thumb');
    expect(ks).toContain('kicker');
    expect(ks).not.toContain('compact');
  });

  it('still collapses a genuinely bare entry — no image, no summary — to compact', () => {
    // The floor lift is gated on HAVING a summary: an entry with neither an image
    // nor any copy has nothing to put in a dek, so it stays a title-only compact
    // rather than an empty kicker.
    const entries = many(80, (index) =>
      entryAt(index, { subscriptionId: (index % 6) + 1, summary: null }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(ks).toContain('compact');
  });

  it('never renders a bare entry as a kicker — a dek-less kicker is only a taller compact', () => {
    // A `kicker` shows a title AND a dek; with no summary the dek is empty, so a
    // bare entry has no business in one. Every block collapses to `compact`, even
    // from a quote/kicker slot that would otherwise demote to a dek-less kicker.
    const entries = many(80, (index) =>
      entryAt(index, { subscriptionId: (index % 6) + 1, summary: null }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(ks.every((kind) => kind === 'compact')).toBe(true);
  });

  it('never offers a post a kicker or a quote, which would render without their copy', () => {
    // A post's text is its headline, so a block shows it no dek and no pull-quote.
    const summary = 'A long post body that would otherwise fill a pull quote. '.repeat(8);
    const entries = many(80, (index) =>
      entryAt(index, { subscriptionId: (index % 6) + 1, summary, titleDerived: true }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: true, complete: true }));
    expect(ks.every((kind) => kind === 'compact')).toBe(true);
  });

  it('does not count posts toward a text-rich view', () => {
    const summary = 'A long post body that would otherwise fill a pull quote. '.repeat(8);
    const entries = many(80, (index) =>
      index % 4 === 0
        ? big(index, { subscriptionId: (index % 6) + 1 })
        : entryAt(index, { subscriptionId: (index % 6) + 1, summary, titleDerived: true }),
    );
    const ks = kinds(planMagazine({ items: entries, grouping: false, complete: true }));
    expect(ks).toContain('hero');
  });

  it('is prefix-stable for a short-summary, image-less feed', () => {
    const summary =
      'A short plain-text feed description, the kind a wire RSS item ships in its body.';
    const entries = many(120, (index) =>
      entryAt(index, { subscriptionId: (index % 6) + 1, summary }),
    );
    const first = planMagazine({ items: entries.slice(0, 60), grouping: true, complete: false });
    const full = planMagazine({ items: entries, grouping: true, complete: true });
    expect(kinds(full).slice(0, first.length)).toEqual(kinds(first));
  });

  it('collapses back-to-back bursts that a positional trailing guard would have blocked', () => {
    // A (14) is immediately followed by B (12): A's next entries are a single
    // other source. The old >=2-others-in-the-next-8 guard blocked A; the 24h
    // gate collapses both.
    const entries = [
      ...many(14, (index) => big(index, { subscriptionId: 1, source: 'A', publishedAt: at(1) })),
      ...many(12, (index) =>
        big(100 + index, { subscriptionId: 2, source: 'B', publishedAt: at(2) }),
      ),
      ...many(3, (index) =>
        big(200 + index, {
          subscriptionId: index + 2,
          source: `c${index + 2}`,
          publishedAt: at(4),
        }),
      ),
    ];
    const groups = planMagazine({ items: entries, grouping: true, complete: true }).filter(
      (block) => block.kind === 'group',
    );
    expect(groups.length).toBe(2);
    expect(groups.every((block) => block.kind === 'group' && block.entries.length >= 1)).toBe(true);
  });

  /** The image family's pages in order, each as long as the template it was given. */
  const imagePages = (blocks: MagazineBlock[]): MagazineBlock[][] => {
    const pages: MagazineBlock[][] = [];
    let start = 0;
    for (let page = 0; start < blocks.length; page++) {
      const length = templateFor(page, IMAGE_TEMPLATES).length;
      pages.push(blocks.slice(start, start + length));
      start += length;
    }
    return pages;
  };
  const height = (page: MagazineBlock[]): number =>
    page.reduce(
      (sum, block) =>
        sum + (block.kind === 'group' ? 0 : blockHeight(block.kind, block.entry, block.story)),
      0,
    );

  /** Fills a `wide` but no large card, so nothing is dealt and the plain cap holds. */
  const medium = (id: number): EntryDto => big(id, { imageWidth: 450, imageHeight: 300 });
  /** A cover takes the place of a link the page already budgeted, so the cap holds for that link. */
  const isWithinCap = (page: MagazineBlock[]): boolean => {
    const covers = page.filter((block) => block.kind === 'linkCover').length;
    return height(page) - covers * (BLOCK_HEIGHT.linkCover - BLOCK_HEIGHT.link) <= PAGE_HEIGHT_CAP;
  };

  it.each([linkShare, mediaShare])('keeps a page given a large card under its own cap', (share) => {
    const entries = many(120, (index) => (index % 6 === 0 ? share(index) : big(index)));
    const pages = imagePages(planMagazine({ items: entries, grouping: false, complete: true }));

    expect(pages.some((page) => height(page) > PAGE_HEIGHT_CAP)).toBe(true);
    expect(pages.every((page) => height(page) <= FEATURED_PAGE_HEIGHT_CAP)).toBe(true);
  });

  describe('a link share', () => {
    it('is a link block or its cover in whatever slot it lands', () => {
      const entries = many(60, (index) =>
        index % 3 === 0 ? linkShare(index, { subscriptionId: 2 }) : big(index),
      );
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      const linkKinds = blocks
        .filter((block) => block.kind !== 'group' && block.entry.linkCards.length > 0)
        .map((block) => block.kind);
      expect(linkKinds).toHaveLength(20);
      expect(new Set(linkKinds)).toEqual(new Set(['link', 'linkCover']));
    });

    it('never reaches past a link share, which would hand its block to an entry without cards', () => {
      const entries = many(
        60,
        (index) => [entryAt(index, { summary: null }), linkShare(index), big(index)][index % 3],
      );
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      expect(
        blocks
          .filter((block) => block.kind === 'link')
          .every((block) => block.kind === 'link' && block.entry.linkCards.length > 0),
      ).toBe(true);
    });

    it('keeps the kinds of a link share without cards and of an article with them', () => {
      const entries = many(60, (index) =>
        index % 2 === 0
          ? entryAt(index, { titleDerived: true, share: 'link' })
          : big(index, { linkCards: [CARD] }),
      );
      const blockKinds = kinds(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(blockKinds).not.toContain('link');
      expect(blockKinds).toContain('hero');
    });

    it('is a link block while it is still being completed, before it has any card', () => {
      const entries = many(60, (index) =>
        index % 3 === 0
          ? big(index, { titleDerived: true, share: 'link', pending: true })
          : big(index),
      );
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      const pendingKinds = blocks
        .filter((block) => block.kind !== 'group' && block.entry.pending)
        .map((block) => block.kind);
      expect(pendingKinds).toHaveLength(20);
      expect(new Set(pendingKinds)).toEqual(new Set(['link', 'linkCover']));
    });

    it('covers some links in a list of posts too, and adds no other large card', () => {
      const card = { ...CARD, imageUrl: 'https://i/link.jpg' };
      const posts = many(60, (index) =>
        entryAt(index, { titleDerived: true, share: 'link', linkCards: [card] }),
      );
      const dealt = kinds(planMagazine({ items: posts, grouping: false, complete: true }));

      expect(new Set(dealt)).toEqual(new Set(['link', 'linkCover']));
      const covers = dealt.filter((kind) => kind === 'linkCover').length;
      expect(dealt.length / covers).toBeGreaterThanOrEqual(4);
      expect(dealt.length / covers).toBeLessThan(10);
    });

    it.each<[string, Partial<LinkCardDto>]>([
      ['a picture', { imageUrl: 'https://i/link.jpg' }],
      ['no picture', { imageUrl: null }],
      ['a headline too long for a cover', { title: 'a'.repeat(111) }],
    ])('keeps its plan when posts still being completed get a card with %s', (_case, over) => {
      const shared = (over: Partial<EntryDto>): EntryDto[] =>
        many(60, (index) =>
          index % 3 === 0
            ? big(index, { titleDerived: true, share: 'link', ...over })
            : photo(index),
        );
      const card = { ...CARD, ...over };
      const plan = (items: EntryDto[]): string[] =>
        kinds(planMagazine({ items, grouping: false, complete: true }));

      expect(plan(shared({ pending: true }))).toEqual(plan(shared({ linkCards: [card] })));
    });

    it('keeps the kind of a pending article, which shares nothing', () => {
      const entries = many(60, (index) => big(index, { pending: true }));
      const blockKinds = kinds(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(blockKinds).not.toContain('link');
    });

    it('counts a link block against the page height cap', () => {
      const entries = many(120, (index) => (index % 6 === 0 ? linkShare(index) : medium(index)));
      const pages = imagePages(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(pages.some((page) => page.some((block) => block.kind === 'link'))).toBe(true);
      expect(pages.every(isWithinCap)).toBe(true);
    });

    it('keeps the cap when the tallest slot reaches ahead past an image-less entry', () => {
      const entries = many(120, (index) =>
        index % 6 === 0
          ? linkShare(index)
          : index % 6 === 1
            ? entryAt(index, { summary: null })
            : medium(index),
      );
      const pages = imagePages(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(pages.every(isWithinCap)).toBe(true);
    });

    it('keeps the cap after settling lifts an image-less entry to its kicker', () => {
      const entries = many(60, (index) =>
        index % 5 === 0 || index % 5 === 2 ? medium(index) : entryAt(index),
      );
      const pages = imagePages(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(pages.every(isWithinCap)).toBe(true);
    });
  });

  describe('a media share', () => {
    it('is a media block in whatever slot it lands', () => {
      const entries = many(60, (index) =>
        index % 3 === 0 ? mediaShare(index, { subscriptionId: 2 }) : big(index),
      );
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      const shareKinds = blocks
        .filter((block) => block.kind !== 'group' && block.entry.share === 'media')
        .map((block) => block.kind);
      expect(shareKinds).toHaveLength(20);
      expect(shareKinds.every((kind) => kind === 'media')).toBe(true);
    });

    it('counts a media block against the page height cap', () => {
      const entries = many(120, (index) => (index % 6 === 0 ? mediaShare(index) : medium(index)));
      const pages = imagePages(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(pages.some((page) => page.some((block) => block.kind === 'media'))).toBe(true);
      expect(pages.every(isWithinCap)).toBe(true);
    });

    it('keeps the cap when the tallest slot reaches ahead past an image-less entry', () => {
      const entries = many(120, (index) =>
        index % 6 === 0
          ? mediaShare(index)
          : index % 6 === 1
            ? entryAt(index, { summary: null })
            : medium(index),
      );
      const pages = imagePages(planMagazine({ items: entries, grouping: false, complete: true }));

      expect(pages.every(isWithinCap)).toBe(true);
    });

    it('keeps the entries in order when a media share sits within reach of the tallest slot', () => {
      const entries = many(40, (index) => cycle(index, [big, imageless, mediaShare, big]));
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      const order = blocks.flatMap((block) => (block.kind === 'group' ? [] : [block.entry.id]));
      expect(order).toEqual(entries.map((entry) => entry.id));
    });

    it('budgets a page around the media block it will hold, demoting the slot before it', () => {
      const entries = many(40, (index) => cycle(index, [big, big, mediaShare, imageless]));
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      expect(blocks.slice(0, 3).map((block) => block.kind)).toEqual(['thumb', 'split', 'media']);
    });

    it('lets a slot that can be filled reach ahead although a media slot is taller', () => {
      const entries = many(40, (index) => cycle(index, [big, mediaShare, imageless, imageless]));
      const blocks = planMagazine({ items: entries, grouping: false, complete: true });

      expect(planned(blocks.slice(6, 9))).toEqual(['split9', 'compact7', 'compact8']);
    });
  });

  describe('a quote share', () => {
    const shortQuote = quoteShare(2, { quote: aQuotedPost({ text: 'Short.' }) });
    const tallQuote = quoteShare(2, {
      quote: aQuotedPost({
        text: Array.from({ length: 8 }, () => 'line').join('\n'),
        media: [{ url: 'https://v.example/p.m3u8', kind: 'video', width: 1080, height: 1920 }],
      }),
    });
    const firstPage = (quote: EntryDto): MagazineBlock[] => {
      const entries = [big(1), quote, ...many(10, (index) => big(index + 2))];
      return planMagazine({ items: entries, grouping: false, complete: true }).slice(0, 6);
    };
    const restOfPage = BLOCK_HEIGHT.wide + 2 * BLOCK_HEIGHT.thumb + 2 * BLOCK_HEIGHT.split;

    it('is a quoting block in whatever slot it lands', () => {
      expect(firstPage(shortQuote)[1].kind).toBe('quoting');
    });

    it('takes its block height from its entry, so a tall one demotes the hero-sized slot above it', () => {
      expect(quotingHeight(shortQuote) + restOfPage).toBeLessThanOrEqual(1100);
      expect(quotingHeight(tallQuote) + restOfPage).toBeGreaterThan(1100);

      expect(firstPage(shortQuote)[0].kind).toBe('wide');
      expect(firstPage(tallQuote)[0].kind).not.toBe('wide');
    });
  });

  describe('a Trending story (#2328)', () => {
    it('plans like its lead and keeps its story', () => {
      const anImageArticle = aStoryArticle(big(1));
      const story = aStory({ articles: [anImageArticle, aStoryArticle({ id: 2 })] });

      const storyPlan = planMagazine({ items: [story], grouping: false, complete: true });
      const leadPlan = planMagazine({ items: [anImageArticle], grouping: false, complete: true });

      expect(kinds(storyPlan)).toEqual(kinds(leadPlan));
      expect(storyPlan[0].kind !== 'group' && storyPlan[0].story).toBe(story);
      expect(leadPlan[0].kind !== 'group' && leadPlan[0].story).toBeNull();
    });
  });
});

describe('a list that keeps its order (#3287)', () => {
  const small = (id: number): EntryDto => big(id, { imageWidth: 240, imageHeight: 160 });
  const large = (id: number): EntryDto => big(id, { imageWidth: 1024, imageHeight: 683 });
  const behindFive = (first: EntryDto): EntryDto[] => [
    first,
    ...many(5, (index) => large(index + 1)),
  ];
  const planInOrder = (items: EntryDto[]): MagazineBlock[] =>
    planMagazine({ items, grouping: false, complete: true, keepsOrder: true });
  const order = (blocks: MagazineBlock[]): number[] =>
    blocks.flatMap((block) => (block.kind === 'group' ? [] : [block.entry.id]));

  it('opens on its first entry although only a later one has a large picture', () => {
    const blocks = planInOrder(behindFive(small(1)));

    expect(order(blocks)).toEqual([1, 2, 3, 4, 5, 6]);
    expect(LARGE_IMAGE_KINDS).not.toContain(blocks[0].kind);
  });

  it('opens on its first entry without any picture', () => {
    const blocks = planInOrder(behindFive(entryAt(1)));

    expect(order(blocks)).toEqual([1, 2, 3, 4, 5, 6]);
    expect(LARGE_IMAGE_KINDS).not.toContain(blocks[0].kind);
  });

  it('never lets the tallest slot reach ahead', () => {
    const entries = many(15, (index) => (index % 3 === 0 ? large(index) : small(index)));

    expect(order(planInOrder(entries))).toEqual(entries.map(({ id }) => id));
  });

  it('still opens on a picture when it does not keep its order', () => {
    const blocks = planMagazine({
      items: behindFive(small(1)),
      grouping: false,
      complete: true,
    });

    expect(order(blocks)[0]).toBe(2);
  });
});
