import { hostLabelOf, hostOf, isHttpUrl, parseHttpUrl, parseUrl, stripWww } from './url-host';

it('parses a URL around stray whitespace', () => {
  expect(parseUrl(' https://example.com/a ')?.pathname).toBe('/a');
});

it('reads no URL from text that is none', () => {
  expect(parseUrl('not a url')).toBeNull();
});

it('names a host without its www.', () => {
  expect(hostOf(new URL('https://www.example.com/a'))).toBe('example.com');
  expect(hostOf(new URL('https://news.example.com/a'))).toBe('news.example.com');
});

it('labels an address with its host, and text that is no address with itself', () => {
  expect(hostLabelOf('https://www.example.com/a')).toBe('example.com');
  expect(hostLabelOf('not a url')).toBe('not a url');
});

it('strips only a leading www. from a bare host', () => {
  expect(stripWww('www.example.com')).toBe('example.com');
  expect(stripWww('wwwexample.com')).toBe('wwwexample.com');
  expect(stripWww('news.www.example.com')).toBe('news.www.example.com');
});

it('reads only http and https addresses as web URLs', () => {
  expect(parseHttpUrl('https://example.com/a')?.origin).toBe('https://example.com');
  expect(parseHttpUrl('javascript:alert(1)')).toBeNull();
  expect(parseHttpUrl('mailto:a@example.com')).toBeNull();
  expect(parseHttpUrl('not a url')).toBeNull();
});

it('tells an absolute http(s) URL from any other', () => {
  expect(isHttpUrl('HTTPS://x.test/a.jpg')).toBe(true);
  expect(isHttpUrl('http://x.test/a.jpg')).toBe(true);
  expect(isHttpUrl('//x.test/a.jpg')).toBe(false);
  expect(isHttpUrl('javascript:alert(1)')).toBe(false);
  expect(isHttpUrl('blob:https://x.test/7f3')).toBe(false);
});
