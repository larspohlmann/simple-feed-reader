import { TagDto } from '../models';
import { makeNetworkSavedFeed, makeSubscription } from '../testing/subscription.factory';
import { makeTag } from '../testing/tag.factory';
import {
  keepsSavedFirst,
  sumEntries,
  suggestedTags,
  untaggedDropPosition,
  untaggedSubscriptions,
} from './subscription-derivations';
import { VisibilitySwitches } from './visibility';
import { tagsById } from './tag-ancestry';

const news = makeTag(1, 'News');
const tech = makeTag(2, 'Tech');
const music = makeTag(3, 'Music');
const science = makeTag(4, 'Science');
const culture = makeTag(5, 'Culture');

describe('suggestedTags', () => {
  const subscriptions = [
    makeSubscription({ id: 10, createdAt: '2026-01-01T00:00:00Z', tags: [culture] }),
    makeSubscription({ id: 11, createdAt: '2026-03-01T00:00:00Z', tags: [news, tech] }),
    makeSubscription({ id: 12, createdAt: '2026-02-01T00:00:00Z', tags: [tech, music] }),
    makeSubscription({ id: 13, createdAt: '2026-04-01T00:00:00Z', tags: [science] }),
  ];

  const names = (tags: TagDto[]): string[] => tags.map((suggested) => suggested.name);

  it('lists the tags of the newest subscriptions first, each once, at most four', () => {
    expect(names(suggestedTags(subscriptions, new Set(), null))).toEqual([
      'Science',
      'News',
      'Tech',
      'Music',
    ]);
  });

  it('leaves out tags already selected', () => {
    expect(names(suggestedTags(subscriptions, new Set([4, 2]), null))).toEqual([
      'News',
      'Music',
      'Culture',
    ]);
  });

  it('skips the subscription being edited', () => {
    expect(names(suggestedTags(subscriptions, new Set(), 13))).toEqual([
      'News',
      'Tech',
      'Music',
      'Culture',
    ]);
  });

  it('suggests nothing when no subscription carries a tag', () => {
    expect(suggestedTags([makeSubscription()], new Set(), null)).toEqual([]);
  });
});

describe('sumEntries', () => {
  const reading = makeTag(10, 'Reading');
  const longReads = makeTag(11, 'Long reads', { parentId: 10 });
  const switchesWith = (
    tags: readonly TagDto[],
    allItemsExcluded: readonly ('bluesky' | 'mastodon')[] = [],
  ): VisibilitySwitches => ({
    tagsById: tagsById(tags),
    excludedNetworks: {
      allItems: new Set(allItemsExcluded),
      forYou: new Set(),
      yourStream: new Set(),
      savedSearches: new Set(),
      trending: new Set(),
    },
  });
  const plain = makeSubscription({ id: 1, entryCount: 5 });

  it('adds up every feed All items shows', () => {
    const tagged = makeSubscription({ id: 2, entryCount: 7, tags: [longReads] });

    expect(sumEntries([plain, tagged], switchesWith([reading, longReads]))).toBe(12);
  });

  it('skips a feed whose own flag is off', () => {
    const own = makeSubscription({ id: 2, entryCount: 7, includeInAllItems: false });

    expect(sumEntries([plain, own], switchesWith([]))).toBe(5);
  });

  it('skips a feed whose tag is switched off', () => {
    const tagged = makeSubscription({ id: 2, entryCount: 7, tags: [reading] });

    expect(
      sumEntries([plain, tagged], switchesWith([{ ...reading, includeInAllItems: false }])),
    ).toBe(5);
  });

  it("skips a feed whose subtag's parent is switched off", () => {
    const tagged = makeSubscription({ id: 2, entryCount: 7, tags: [longReads] });

    expect(
      sumEntries(
        [plain, tagged],
        switchesWith([{ ...reading, includeInAllItems: false }, longReads]),
      ),
    ).toBe(5);
  });

  it('skips a feed whose network is switched off', () => {
    const social = makeSubscription({
      id: 2,
      entryCount: 7,
      social: { network: 'mastodon', kind: 'profile', accountId: null },
    });

    expect(sumEntries([plain, social], switchesWith([], ['mastodon']))).toBe(5);
  });
});

describe('untaggedSubscriptions', () => {
  it('puts the saved feed first, the others by position', () => {
    const saved = makeSubscription({ id: 9, sourceFormat: 'saved', position: 5 });
    const first = makeSubscription({ id: 1, position: 0 });
    const second = makeSubscription({ id: 2, position: 7 });
    expect(
      untaggedSubscriptions([second, saved, first]).map((subscription) => subscription.id),
    ).toEqual([9, 1, 2]);
  });

  it('pins Saved articles only, not a network saved feed', () => {
    const savedArticles = makeSubscription({ id: 9, sourceFormat: 'saved', position: 5 });
    const savedFromBluesky = makeNetworkSavedFeed('bluesky', { id: 8, position: 0 });
    const one = makeSubscription({ id: 1, position: 1 });
    expect(
      untaggedSubscriptions([savedFromBluesky, one, savedArticles]).map(
        (subscription) => subscription.id,
      ),
    ).toEqual([9, 8, 1]);
  });

  it('orders by position when no saved feed is untagged', () => {
    const tagged = makeSubscription({ id: 3, sourceFormat: 'saved', tags: [news] });
    const untagged = [
      makeSubscription({ id: 2, position: 1 }),
      makeSubscription({ id: 1, position: 0 }),
      tagged,
    ];
    expect(untaggedSubscriptions(untagged).map((subscription) => subscription.id)).toEqual([1, 2]);
  });
});

describe('untaggedDropPosition', () => {
  const saved = makeSubscription({ id: 9, sourceFormat: 'saved' });
  const one = makeSubscription({ id: 1 });
  const two = makeSubscription({ id: 2 });

  it('counts below the pinned Saved articles', () => {
    expect(untaggedDropPosition([saved, one, two], 2)).toBe(1);
  });

  it('keeps the index without the pin', () => {
    expect(untaggedDropPosition([one, two], 2)).toBe(2);
    expect(untaggedDropPosition([makeNetworkSavedFeed('bluesky', { id: 8 }), one], 1)).toBe(1);
  });

  it('never goes below 0', () => {
    expect(untaggedDropPosition([saved, one], 0)).toBe(0);
    expect(untaggedDropPosition([], 0)).toBe(0);
  });
});

describe('keepsSavedFirst', () => {
  const saved = makeSubscription({ id: 9, sourceFormat: 'saved' });
  const one = makeSubscription({ id: 1 });
  const two = makeSubscription({ id: 2 });
  const savedFromBluesky = makeNetworkSavedFeed('bluesky', { id: 8 });

  it('keeps another feed off index 0 while a saved feed leads', () => {
    expect(keepsSavedFirst([saved, one], one, 0)).toBe(false);
    expect(keepsSavedFirst([saved, one], one, 1)).toBe(true);
  });

  it('keeps the saved feed at index 0', () => {
    expect(keepsSavedFirst([saved, one], saved, 0)).toBe(true);
    expect(keepsSavedFirst([saved, one], saved, 1)).toBe(false);
  });

  it('lets a network saved feed and another feed move freely below Saved articles', () => {
    const list = [saved, savedFromBluesky, one];
    expect(keepsSavedFirst(list, savedFromBluesky, 1)).toBe(true);
    expect(keepsSavedFirst(list, one, 1)).toBe(true);
    expect(keepsSavedFirst(list, one, 2)).toBe(true);
  });

  it('allows any index when only a network saved feed leads', () => {
    expect(keepsSavedFirst([savedFromBluesky, one], one, 0)).toBe(true);
  });

  it('allows any index without a saved feed', () => {
    expect(keepsSavedFirst([one, two], two, 0)).toBe(true);
  });
});
