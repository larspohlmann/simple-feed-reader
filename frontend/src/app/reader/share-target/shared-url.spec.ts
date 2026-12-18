import { findSharedUrl, type SharedFields } from './shared-url';

function fields(overrides: Partial<SharedFields>): SharedFields {
  return { url: null, text: null, title: null, ...overrides };
}

describe('findSharedUrl', () => {
  it('prefers the url field', () => {
    expect(findSharedUrl(fields({ url: 'https://a.example/p', text: 'https://b.example' }))).toBe(
      'https://a.example/p',
    );
  });

  it('finds an address inside the text', () => {
    expect(findSharedUrl(fields({ text: 'Look at this https://a.example/p?x=1 via App' }))).toBe(
      'https://a.example/p?x=1',
    );
  });

  it('falls back to the title when url is empty', () => {
    expect(findSharedUrl(fields({ url: '', title: 'https://a.example/t' }))).toBe(
      'https://a.example/t',
    );
  });

  it('strips trailing sentence punctuation', () => {
    expect(findSharedUrl(fields({ text: 'Read this: https://a.example/x.' }))).toBe(
      'https://a.example/x',
    );
  });

  it('strips a wrapping parenthesis', () => {
    expect(findSharedUrl(fields({ text: '(https://a.example/x)' }))).toBe('https://a.example/x');
  });

  it('keeps balanced parentheses', () => {
    expect(findSharedUrl(fields({ text: 'https://en.wikipedia.org/wiki/Foo_(bar)' }))).toBe(
      'https://en.wikipedia.org/wiki/Foo_(bar)',
    );
  });

  it('accepts an upper-case scheme', () => {
    expect(findSharedUrl(fields({ text: 'HTTPS://A.example/p' }))).toBe('HTTPS://A.example/p');
  });

  it('ignores other schemes', () => {
    expect(
      findSharedUrl(
        fields({ url: 'javascript:alert(1)', text: 'ftp://x.example hello', title: 'no address' }),
      ),
    ).toBeNull();
  });

  it('skips a non-web url field and reads the text', () => {
    expect(
      findSharedUrl(fields({ url: 'javascript:alert(1)', text: 'see https://a.example/p' })),
    ).toBe('https://a.example/p');
  });

  it('treats a bare scheme as no address', () => {
    expect(findSharedUrl(fields({ text: 'https://.' }))).toBeNull();
  });

  it('returns null when nothing is shared', () => {
    expect(findSharedUrl(fields({}))).toBeNull();
  });
});
