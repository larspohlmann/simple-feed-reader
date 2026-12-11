import { entrySortTime } from './entry-sort-time';

describe('entrySortTime', () => {
  it('is the published time when the feed gave one in the past', () => {
    expect(
      entrySortTime({ publishedAt: '2026-01-01T00:00:00Z', createdAt: '2026-02-01T00:00:00Z' }),
    ).toBe(Date.parse('2026-01-01T00:00:00Z'));
  });

  it('is the fetch time when the feed gave none', () => {
    expect(entrySortTime({ publishedAt: null, createdAt: '2026-02-01T00:00:00Z' })).toBe(
      Date.parse('2026-02-01T00:00:00Z'),
    );
  });

  it('is the fetch time for a publish date in the future', () => {
    expect(
      entrySortTime({ publishedAt: '2027-01-01T00:00:00Z', createdAt: '2026-02-01T00:00:00Z' }),
    ).toBe(Date.parse('2026-02-01T00:00:00Z'));
  });
});
