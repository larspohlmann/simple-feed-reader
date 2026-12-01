import { splitHashtags } from './hashtags';

describe('splitHashtags', () => {
  it('cuts the hashtags out of the words around them', () => {
    expect(splitHashtags('Did #Indymedia go on the #DarkNet?')).toEqual([
      { text: 'Did ', hashtag: false },
      { text: '#Indymedia', hashtag: true },
      { text: ' go on the ', hashtag: false },
      { text: '#DarkNet', hashtag: true },
      { text: '?', hashtag: false },
    ]);
  });

  it('finds a hashtag at the start of a line and with letters beyond ASCII', () => {
    expect(splitHashtags('one\n#Grüße_2')).toEqual([
      { text: 'one\n', hashtag: false },
      { text: '#Grüße_2', hashtag: true },
    ]);
  });

  it.each([
    ['a number', 'issue #42 again'],
    ['an anchor in a link', 'see a.test/page#section'],
    ['an html entity', 'fish &#38; chips'],
    ['a doubled sign', 'shout ##loud'],
  ])('leaves %s as plain words', (_case, text) => {
    expect(splitHashtags(text)).toEqual([{ text, hashtag: false }]);
  });

  it('gives no piece for no text', () => {
    expect(splitHashtags('')).toEqual([]);
  });
});
