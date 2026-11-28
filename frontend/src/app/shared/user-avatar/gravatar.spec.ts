import { gravatarUrl, gravatarUrlFor, normalizeEmail, sha256Hex } from './gravatar';

describe('normalizeEmail', () => {
  it('trims and lower-cases', () => {
    expect(normalizeEmail('  Foo@Example.COM ')).toBe('foo@example.com');
  });
});

describe('sha256Hex', () => {
  it('produces the known SHA-256 vector for "abc"', async () => {
    expect(await sha256Hex('abc')).toBe(
      'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
    );
  });
});

describe('gravatarUrl', () => {
  it('builds a sized avatar URL that 404s when there is no avatar', () => {
    const url = gravatarUrl('deadbeef', 48);
    expect(url).toBe('https://www.gravatar.com/avatar/deadbeef?s=48&d=404');
  });
});

describe('gravatarUrlFor', () => {
  afterEach(() => jest.restoreAllMocks());

  it('hashes the normalised email into a sized avatar URL', async () => {
    const hash = await sha256Hex('foo@example.com');

    expect(await gravatarUrlFor('  Foo@Example.COM ', 48)).toBe(gravatarUrl(hash, 48));
  });

  it('resolves null when the email cannot be hashed', async () => {
    jest.spyOn(crypto.subtle, 'digest').mockRejectedValue(new Error('no crypto'));

    expect(await gravatarUrlFor('foo@example.com', 48)).toBeNull();
  });
});
