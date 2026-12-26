import { parseImageAddress } from './image-address';

describe('parseImageAddress', () => {
  it.each([
    ['https://images.example.com', 'https://images.example.com'],
    ['http://localhost:3333', 'http://localhost:3333'],
    ['  https://images.example.com/reader//  ', 'https://images.example.com/reader'],
    ['HTTPS://Images.Example.com', 'https://images.example.com'],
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
  ])('reads no address from %j', (typed) => {
    expect(parseImageAddress(typed)).toBeNull();
  });

  it('takes at most 255 characters', () => {
    const longest = 'https://example.com/'.padEnd(255, 'a');

    expect(parseImageAddress(longest)).toBe(longest);
    expect(parseImageAddress(`${longest}a`)).toBeNull();
  });
});
