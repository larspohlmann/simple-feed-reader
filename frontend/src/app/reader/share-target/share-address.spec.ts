import { buildShareAddress } from './share-address';

describe('buildShareAddress', () => {
  it('builds the share address from the base, keeping a subpath', () => {
    expect(buildShareAddress('https://example.org/')).toBe('https://example.org/?share_url=');
    expect(buildShareAddress('https://example.org/reader/')).toBe(
      'https://example.org/reader/?share_url=',
    );
  });
});
