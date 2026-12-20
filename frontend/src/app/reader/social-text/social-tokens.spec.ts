import { splitSocialTokens } from './social-tokens';

describe('splitSocialTokens', () => {
  it('cuts the hashtags out of the words around them', () => {
    expect(splitSocialTokens('Did #Indymedia go on the #DarkNet?')).toEqual([
      { text: 'Did ', kind: 'text' },
      { text: '#Indymedia', kind: 'hashtag' },
      { text: ' go on the ', kind: 'text' },
      { text: '#DarkNet', kind: 'hashtag' },
      { text: '?', kind: 'text' },
    ]);
  });

  it('finds a hashtag at the start of a line and with letters beyond ASCII', () => {
    expect(splitSocialTokens('one\n#Grüße_2')).toEqual([
      { text: 'one\n', kind: 'text' },
      { text: '#Grüße_2', kind: 'hashtag' },
    ]);
  });

  it.each([
    ['a local Mastodon mention', '@lastfm'],
    ['a remote Mastodon mention', '@witchescauldron@kolektiva.social'],
    ['a Bluesky handle', '@alice.bsky.social'],
  ])('cuts out %s', (_case, mention) => {
    expect(splitSocialTokens(`ask ${mention}, please`)).toEqual([
      { text: 'ask ', kind: 'text' },
      { text: mention, kind: 'mention' },
      { text: ', please', kind: 'text' },
    ]);
  });

  it('leaves the full stop that ends a sentence out of a mention', () => {
    expect(splitSocialTokens('thanks @bea.')).toEqual([
      { text: 'thanks ', kind: 'text' },
      { text: '@bea', kind: 'mention' },
      { text: '.', kind: 'text' },
    ]);
  });

  it.each([
    ['a number', 'issue #42 again'],
    ['an html entity', 'fish &#38; chips'],
    ['a doubled sign', 'shout ##loud'],
    ['an email address', 'write to bea@example.com'],
    ['a lone at sign', 'meet @ noon'],
  ])('leaves %s as plain words', (_case, text) => {
    expect(splitSocialTokens(text)).toEqual([{ text, kind: 'text' }]);
  });

  it.each([
    ['a written-out link', 'https://bubbles.town', 'bubbles.town'],
    [
      'a link with www and a trailing slash',
      'https://www.lars-pohlmann.de/feeds/',
      'lars-pohlmann.de/feeds',
    ],
    ['a shortened link', 'politi.co/3WPZZF1', 'politi.co/3WPZZF1'],
    ['a link with an anchor', 'a.test/page#section', 'a.test/page#section'],
    ['a link to a profile', 'https://m.example/@bea', 'm.example/@bea'],
    [
      'a long link',
      'https://news.example/2026/12/a-very-long-article-slug',
      'news.example/2026/12/a-very-l…',
    ],
  ])('shows %s short', (_case, link, short) => {
    expect(splitSocialTokens(`I enjoy ${link}, really`)).toEqual([
      { text: 'I enjoy ', kind: 'text' },
      { text: short, kind: 'link' },
      { text: ', really', kind: 'text' },
    ]);
  });

  it('keeps the full stop that ends a sentence out of a link', () => {
    expect(splitSocialTokens('Read https://a.test/x.')).toEqual([
      { text: 'Read ', kind: 'text' },
      { text: 'a.test/x', kind: 'link' },
      { text: '.', kind: 'text' },
    ]);
  });

  it('shows the three dots a network shortened a link with as an ellipsis inside it', () => {
    expect(splitSocialTokens('my own lars-pohlmann.de/simplefeedre... to work')).toEqual([
      { text: 'my own ', kind: 'text' },
      { text: 'lars-pohlmann.de/simplefeedre…', kind: 'link' },
      { text: ' to work', kind: 'text' },
    ]);
  });

  it('drops a link the excerpt cut off', () => {
    expect(splitSocialTokens('could do exactly that https://www.')).toEqual([
      { text: 'could do exactly that ', kind: 'text' },
      { text: '.', kind: 'text' },
    ]);
  });

  it('gives no piece for no text', () => {
    expect(splitSocialTokens('')).toEqual([]);
  });
});
