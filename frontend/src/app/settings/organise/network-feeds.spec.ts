import { SocialFeedRefDto } from '../../reader/social-feed';
import { makeNetworkSavedFeed, makeSubscription } from '../../reader/testing/subscription.factory';
import { networkFeeds } from './network-feeds';

const social = (id: number, ref: SocialFeedRefDto) =>
  makeSubscription({ id, feedId: id, title: `feed ${id}`, social: ref });

describe('networkFeeds', () => {
  it('lists a network, then its searches, then its profiles', () => {
    const home = social(1, { network: 'bluesky', kind: 'home', accountId: 1 });
    const search = social(2, { network: 'bluesky', kind: 'search', accountId: 1, query: 'a' });
    const profile = social(3, { network: 'bluesky', kind: 'profile', accountId: null });
    const community = social(4, { network: 'lemmy', kind: 'profile', accountId: null });

    const entries = networkFeeds([community, profile, search, home]);

    expect(entries.map((entry) => entry.key)).toEqual([
      'bluesky',
      'bluesky/search',
      'bluesky/profile',
      'lemmy',
      'lemmy/profile',
    ]);
    expect(entries[0]).toMatchObject({
      parentKey: null,
      network: { name: 'bluesky', feedKind: null },
    });
    expect(entries[0].subscriptions).toEqual([home]);
    expect(entries[0].members).toHaveLength(3);
    expect(entries[0].members).toEqual(expect.arrayContaining([home, search, profile]));
    expect(entries[1]).toMatchObject({
      parentKey: 'bluesky',
      network: { name: 'bluesky', feedKind: 'search' },
    });
    expect(entries[1].subscriptions).toEqual([search]);
    expect(entries[1].members).toEqual([search]);
  });

  it('keeps an empty saved feed, also as the only feed of its network', () => {
    const saved = makeNetworkSavedFeed('mastodon', { entryCount: 0 });

    const entries = networkFeeds([saved]);

    expect(entries.map((entry) => entry.key)).toEqual(['mastodon']);
    expect(entries[0].subscriptions).toEqual([saved]);
    expect(entries[0].members).toEqual([saved]);
  });

  it('leaves feeds of no network out', () => {
    expect(networkFeeds([makeSubscription()])).toEqual([]);
  });
});
