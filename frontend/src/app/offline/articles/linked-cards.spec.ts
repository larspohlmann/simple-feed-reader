import { aLinkCard, anEntry } from '../../../testing/entry-testing';
import { aThreadPost } from '../../../testing/thread-testing';
import { linkedCards } from './linked-cards';

describe('linkedCards', () => {
  it('takes post and thread cards', () => {
    const own = aLinkCard({ url: 'https://news.test/own' });
    const reply = aLinkCard({ url: 'https://news.test/reply' });

    const cards = linkedCards(
      anEntry({
        linkCards: [own],
        thread: [aThreadPost({ linkCard: reply }), aThreadPost({ linkCard: null })],
      }),
    );

    expect(cards).toEqual([own, reply]);
  });

  it('drops duplicates', () => {
    const card = aLinkCard({ url: 'https://news.test/same' });

    const cards = linkedCards(
      anEntry({ linkCards: [card, { ...card }], thread: [aThreadPost({ linkCard: card })] }),
    );

    expect(cards).toEqual([card]);
  });

  it('drops cards without a token or with a non-http url', () => {
    const plain = aLinkCard({ url: 'http://news.test/plain' });

    const cards = linkedCards(
      anEntry({
        linkCards: [
          aLinkCard({ url: 'https://news.test/untokened', readerToken: '' }),
          aLinkCard({ url: 'mailto:someone@news.test' }),
          aLinkCard({ url: 'ftp://news.test/file' }),
          plain,
        ],
      }),
    );

    expect(cards).toEqual([plain]);
  });
});
