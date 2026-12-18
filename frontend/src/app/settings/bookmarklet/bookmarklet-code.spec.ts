import {
  BOOKMARKLET_PREFIX,
  buildBookmarkletCode,
  buildOpenAddress,
  buildSubscribeAddress,
} from './bookmarklet-code';

function runBookmarklet(code: string, pageUrl: string): string {
  const body = decodeURIComponent(code.slice('javascript:'.length));
  const location = { href: pageUrl };
  new Function('location', body)(location);
  return location.href;
}

describe('bookmarklet code', () => {
  it('builds the open address from the base, keeping a subpath', () => {
    expect(buildOpenAddress('https://example.org/')).toBe('https://example.org/?open=');
    expect(buildOpenAddress('https://example.org/reader/')).toBe(
      'https://example.org/reader/?open=',
    );
  });

  it('builds the subscribe address from the base, keeping a subpath', () => {
    expect(buildSubscribeAddress('https://example.org/')).toBe('https://example.org/?subscribe=');
    expect(buildSubscribeAddress('https://example.org/reader/')).toBe(
      'https://example.org/reader/?subscribe=',
    );
  });

  it('starts with the shared prefix', () => {
    expect(buildBookmarkletCode('https://example.org/?open=').startsWith(BOOKMARKLET_PREFIX)).toBe(
      true,
    );
  });

  it('opens the page through the install', () => {
    const code = buildBookmarkletCode('https://example.org/reader/?open=');
    expect(runBookmarklet(code, 'https://news.example/a?b=1&c=2#top')).toBe(
      'https://example.org/reader/?open=' +
        encodeURIComponent('https://news.example/a?b=1&c=2#top'),
    );
  });

  it('survives the browser percent-decode of a subpath escape', () => {
    const code = buildBookmarkletCode('https://example.org/my%20reader/?open=');
    expect(code).toContain('my%2520reader');
    expect(runBookmarklet(code, 'https://news.example/ü')).toBe(
      'https://example.org/my%20reader/?open=' + encodeURIComponent('https://news.example/ü'),
    );
  });

  it('keeps a quote in the address inside the string literal', () => {
    const code = buildBookmarkletCode('https://example.org/a"b/?open=');
    expect(runBookmarklet(code, 'https://x.example/')).toBe(
      'https://example.org/a"b/?open=' + encodeURIComponent('https://x.example/'),
    );
  });

  it('contains no whitespace', () => {
    expect(buildBookmarkletCode('https://example.org/?open=')).not.toMatch(/\s/);
  });

  it('reads no stored secret', () => {
    expect(buildBookmarkletCode('https://example.org/?open=')).not.toMatch(/localStorage/);
  });
});
