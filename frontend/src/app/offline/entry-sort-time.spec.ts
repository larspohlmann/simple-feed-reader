import { entryEffectiveTime, entryKeptTime } from './entry-sort-time';

describe('entryEffectiveTime', () => {
  it('is the published time when the feed gave one in the past', () => {
    expect(
      entryEffectiveTime({
        publishedAt: '2026-01-01T00:00:00Z',
        createdAt: '2026-02-01T00:00:00Z',
      }),
    ).toBe(Date.parse('2026-01-01T00:00:00Z'));
  });

  it('is the fetch time when the feed gave none', () => {
    expect(entryEffectiveTime({ publishedAt: null, createdAt: '2026-02-01T00:00:00Z' })).toBe(
      Date.parse('2026-02-01T00:00:00Z'),
    );
  });

  it('is the fetch time for a publish date in the future', () => {
    expect(
      entryEffectiveTime({
        publishedAt: '2027-01-01T00:00:00Z',
        createdAt: '2026-02-01T00:00:00Z',
      }),
    ).toBe(Date.parse('2026-02-01T00:00:00Z'));
  });
});

describe('entryKeptTime', () => {
  const published = { publishedAt: '2026-01-01T00:00:00Z', createdAt: '2026-02-01T00:00:00Z' };

  it('is the kept time when the entry carries one', () => {
    expect(entryKeptTime({ ...published, keptAt: '2026-12-20T09:30:00+00:00' })).toBe(
      Date.parse('2026-12-20T09:30:00Z'),
    );
  });

  it('is the effective date for an entry stored before the kept time was sent', () => {
    expect(entryKeptTime(published)).toBe(Date.parse('2026-01-01T00:00:00Z'));
  });
});
