import { entryDek, entryHeadline, withoutLinkLines } from './entry-text';
import { anEntry } from '../../../testing/entry-testing';

describe('entryDek', () => {
  it('is the excerpt of an ordinary entry', () => {
    expect(entryDek(anEntry({ excerpt: 'Some copy' }))).toBe('Some copy');
  });

  it('is empty for a post, whose text is already its headline', () => {
    expect(entryDek(anEntry({ excerpt: 'Some copy', titleDerived: true }))).toBe('');
  });
});

describe('entryHeadline', () => {
  it('is empty for an untitled entry', () => {
    expect(entryHeadline(anEntry({ title: '', excerpt: '', titleDerived: true }))).toBe('');
    expect(entryHeadline(anEntry({ title: '', excerpt: '', titleDerived: false }))).toBe('');
  });

  it('is the title of an ordinary entry', () => {
    expect(entryHeadline(anEntry({ title: 'Real', excerpt: 'Body', titleDerived: false }))).toBe(
      'Real',
    );
  });

  it('is the excerpt of a post, whose title only repeats it', () => {
    expect(
      entryHeadline(anEntry({ title: 'Body', excerpt: 'Body and more', titleDerived: true })),
    ).toBe('Body and more');
  });

  it('falls back to the derived title when a post has no excerpt', () => {
    expect(entryHeadline(anEntry({ title: 'null', excerpt: '', titleDerived: true }))).toBe('null');
  });
});

describe('withoutLinkLines', () => {
  it.each([
    ['a link inside the sentence', 'I really enjoy https://bubbles.town\nfor sure'],
    ['a link before hashtags', 'Outages hit Apple https://heise.de/x #Apple'],
    ['a dotted word without a path', 'Built with Node.js'],
  ])('keeps %s', (_case, text) => {
    expect(withoutLinkLines(text)).toBe(text);
  });

  it('drops a line that held only links, shortened or written out', () => {
    expect(withoutLinkLines('Read this\nhttps://a.test/x  slate.trib.al/PYBaii7\nThen this')).toBe(
      'Read this\nThen this',
    );
  });

  it('leaves nothing of a text that is only a link', () => {
    expect(withoutLinkLines('https://a.test/only')).toBe('');
  });
});
