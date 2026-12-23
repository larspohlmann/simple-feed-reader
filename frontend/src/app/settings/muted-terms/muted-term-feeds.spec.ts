import { makeNetworkSavedFeed, makeSubscription } from '../../reader/testing/subscription.factory';
import { SubscriptionDto } from '../../reader/models';
import { ALL_FEEDS, feedOption, namedFeeds, offeredFeeds, shortFeedName } from './muted-term-feeds';

const collator = new Intl.Collator('en', { sensitivity: 'base', numeric: true });

const feed = (id: number, title: string, partial: Partial<SubscriptionDto> = {}): SubscriptionDto =>
  makeSubscription({ id, title, ...partial });

const mastodonFeed = (id: number, title: string): SubscriptionDto =>
  feed(id, title, { social: { network: 'mastodon', accountId: 1, kind: 'home' } });

describe('feedOption', () => {
  it('tells feeds apart by the network, else the site, else the feed address', () => {
    expect(feedOption(mastodonFeed(1, 'Home')).detail).toBe('Mastodon');
    expect(feedOption(feed(2, 'Heise', { siteUrl: 'https://www.heise.de/news' })).detail).toBe(
      'heise.de',
    );
    expect(
      feedOption(feed(3, 'Golem', { siteUrl: null, feedUrl: 'https://rss.golem.de/feed' })).detail,
    ).toBe('rss.golem.de');
  });

  it('carries the id, the title and the icon', () => {
    expect(
      feedOption(feed(4, 'Heise', { faviconUrl: 'https://icons.example/heise.png' })),
    ).toMatchObject({ key: 4, name: 'Heise', faviconUrl: 'https://icons.example/heise.png' });
  });
});

describe('offeredFeeds', () => {
  it('lists the feeds alphabetically by the collator', () => {
    const subscriptions = [feed(1, 'Zeit'), feed(2, 'ärzteblatt'), feed(3, 'Golem')];

    expect(offeredFeeds(subscriptions, 'words', collator).map((option) => option.name)).toEqual([
      'ärzteblatt',
      'Golem',
      'Zeit',
    ]);
  });

  it('offers no "Saved from" feed', () => {
    const subscriptions = [
      feed(1, 'Saved articles', { sourceFormat: 'saved' }),
      makeNetworkSavedFeed('mastodon', { id: 2, title: 'Saved from Mastodon' }),
      feed(3, 'Golem'),
    ];

    expect(offeredFeeds(subscriptions, 'words', collator).map((option) => option.key)).toEqual([3]);
  });

  it('offers only social feeds for an account term', () => {
    const subscriptions = [
      feed(1, 'Golem'),
      mastodonFeed(2, 'Home'),
      makeNetworkSavedFeed('mastodon', { id: 3 }),
    ];

    expect(offeredFeeds(subscriptions, 'account', collator).map((option) => option.key)).toEqual([
      2,
    ]);
  });

  it('keeps two feeds of one title apart by their site', () => {
    const subscriptions = [
      feed(1, 'Politico', { siteUrl: 'https://www.politico.eu' }),
      feed(2, 'Politico', { siteUrl: 'https://www.politico.com' }),
    ];

    expect(offeredFeeds(subscriptions, 'words', collator).map((option) => option.detail)).toEqual([
      'politico.eu',
      'politico.com',
    ]);
  });
});

describe('shortFeedName', () => {
  it.each([
    ['Golem.de', 'Golem.de'],
    [
      'DER SPIEGEL – Schlagzeilen und ausführliche Nachrichten aus aller Welt',
      'DER SPIEGEL – Schlagzeilen…',
    ],
    ['Frankfurter Allgemeine – Nachrichten', 'Frankfurter Allgemeine…'],
    ['Donaudampfschifffahrtsgesellschaft', 'Donaudampfschifffahrtsgesel…'],
  ])('shows %s as %s', (title, short) => {
    expect(shortFeedName(title)).toBe(short);
  });
});

describe('namedFeeds', () => {
  const subscriptions = [
    feed(1, 'Zeit'),
    feed(2, 'Heise'),
    feed(3, 'Tagesschau'),
    feed(4, 'Golem'),
    feed(5, 'Spiegel'),
  ];
  const only = (...subscriptionIds: number[]) => ({ allFeeds: false, subscriptionIds });
  const sorted = [...subscriptions].sort((left, right) =>
    collator.compare(left.title, right.title),
  );

  it('names the first two in the order given and counts the rest', () => {
    expect(namedFeeds(only(1, 2, 3, 4, 5), sorted)).toEqual({
      names: ['Golem', 'Heise'],
      more: 3,
    });
  });

  it('counts an id without a subscription among the rest', () => {
    expect(namedFeeds(only(2, 99), sorted)).toEqual({
      names: ['Heise'],
      more: 1,
    });
  });

  it('gives no names for unknown ids', () => {
    expect(namedFeeds(only(98, 99), sorted)).toEqual({ names: [], more: 2 });
  });

  it('has nothing to name for all feeds', () => {
    expect(namedFeeds(ALL_FEEDS, sorted)).toEqual({ names: [], more: 0 });
  });
});
