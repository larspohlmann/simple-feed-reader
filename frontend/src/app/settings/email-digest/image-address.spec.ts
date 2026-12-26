import { parseImageAddress } from './image-address';

describe('parseImageAddress', () => {
  it.each([
    ['https://images.example.com', 'https://images.example.com'],
    ['http://localhost:3333', 'http://localhost:3333'],
    ['  https://images.example.com/reader//  ', 'https://images.example.com/reader'],
    ['HTTPS://Images.Example.com', 'https://images.example.com'],
    ['http://localhost', 'http://localhost'],
    ['http://reader', 'http://reader'],
    ['http://my_reader-2', 'http://my_reader-2'],
    ['http://my_reader.home-net.lan', 'http://my_reader.home-net.lan'],
    ['https://reader.example.com.', 'https://reader.example.com.'],
    ['https://reader.example.com:8443/app', 'https://reader.example.com:8443/app'],
    ['http://192.168.1.20:3333', 'http://192.168.1.20:3333'],
    ['http://[::1]:3333', 'http://[::1]:3333'],
    ['http://[fd00:0:0:0:0:0:0:12]', 'http://[fd00::12]'],
    ['https://xn--bcher-kva.example', 'https://xn--bcher-kva.example'],
    ['https://bücher.example', 'https://xn--bcher-kva.example'],
    ['https://example.xn--p1ai', 'https://example.xn--p1ai'],
    ['https://example.com/@reader', 'https://example.com/@reader'],
    ['https://example.com/my%20reader', 'https://example.com/my%20reader'],
    ['https://example.com/my reader', 'https://example.com/my%20reader'],
    ["https://example.com/a!$&'()*+,;=:~b", "https://example.com/a!$&'()*+,;=:~b"],
  ])('reads %j as the server keeps it', (typed, address) => {
    expect(parseImageAddress(typed)).toBe(address);
  });

  it.each([
    '',
    'images.example.com',
    'https://',
    'ftp://example.com',
    'https://example.com/?view=all',
    'https://example.com/?',
    'https://example.com/#x',
    'https://example.com/#',
    'https://user:pass@example.com',
    'https://user@example.com',
    'https://:pass@example.com',
    'https://reader,example.com',
    'https://reader.example,com',
    'https://a..example.com',
    'https://.example.com',
    'https://example.com..',
    'https://reader.home-net',
    ...['!', "'", '&', '(', ')', '*', ';', '$', '+', '=', '~', '`'].map(
      (character) => `https://reader${character}x.example.com`,
    ),
    'https://example.com/a[b',
    'https://example.com/a]b',
    'https://example.com/100%',
    'https://example.com/a%zz',
  ])('reads no address from %j', (typed) => {
    expect(parseImageAddress(typed)).toBeNull();
  });

  it('takes at most 255 characters', () => {
    const longest = 'https://example.com/'.padEnd(255, 'a');

    expect(parseImageAddress(longest)).toBe(longest);
    expect(parseImageAddress(`${longest}a`)).toBeNull();
  });
});
