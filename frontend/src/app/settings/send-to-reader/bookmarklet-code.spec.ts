import {
  BOOKMARKLET_PREFIX,
  buildBookmarkletCode,
  buildOpenAddress,
  buildShareAddress,
  buildSubscribeAddress,
} from './bookmarklet-code';

function runBookmarklet(code: string, pageUrl: string): { opened: unknown[][]; href: string } {
  const body = decodeURIComponent(code.slice('javascript:'.length));
  const location = { href: pageUrl };
  const open = jest.fn();
  new Function('location', 'window', body)(location, { open });
  return { opened: open.mock.calls, href: location.href };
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

  it('builds the share address from the base, keeping a subpath', () => {
    expect(buildShareAddress('https://example.org/')).toBe('https://example.org/?share_url=');
    expect(buildShareAddress('https://example.org/reader/')).toBe(
      'https://example.org/reader/?share_url=',
    );
  });

  it('starts with the shared prefix', () => {
    expect(buildBookmarkletCode('https://example.org/?open=').startsWith(BOOKMARKLET_PREFIX)).toBe(
      true,
    );
  });

  it('opens the page through the install in a new tab, without a handle', () => {
    const code = buildBookmarkletCode('https://example.org/reader/?open=');
    expect(runBookmarklet(code, 'https://news.example/a?b=1&c=2#top').opened).toEqual([
      [
        'https://example.org/reader/?open=' +
          encodeURIComponent('https://news.example/a?b=1&c=2#top'),
        '_blank',
        'noopener',
      ],
    ]);
  });

  it('leaves the page where it is', () => {
    const code = buildBookmarkletCode('https://example.org/reader/?open=');
    expect(runBookmarklet(code, 'https://news.example/a').href).toBe('https://news.example/a');
  });

  it('survives the browser percent-decode of a subpath escape', () => {
    const code = buildBookmarkletCode('https://example.org/my%20reader/?open=');
    expect(code).toContain('my%2520reader');
    expect(runBookmarklet(code, 'https://news.example/ü').opened[0][0]).toBe(
      'https://example.org/my%20reader/?open=' + encodeURIComponent('https://news.example/ü'),
    );
  });

  it('keeps a quote in the address inside the string literal', () => {
    const code = buildBookmarkletCode('https://example.org/a"b/?open=');
    expect(runBookmarklet(code, 'https://x.example/').opened[0][0]).toBe(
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
