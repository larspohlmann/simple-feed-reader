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
    ['an anchor in a link', 'see a.test/page#section'],
    ['an html entity', 'fish &#38; chips'],
    ['a doubled sign', 'shout ##loud'],
    ['an email address', 'write to bea@example.com'],
    ['a lone at sign', 'meet @ noon'],
  ])('leaves %s as plain words', (_case, text) => {
    expect(splitSocialTokens(text)).toEqual([{ text, kind: 'text' }]);
  });

  it('gives no piece for no text', () => {
    expect(splitSocialTokens('')).toEqual([]);
  });
});
