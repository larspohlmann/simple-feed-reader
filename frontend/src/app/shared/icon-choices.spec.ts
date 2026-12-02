import { ICON_GROUPS, TAG_COLORS, TAG_ICONS } from './icon-choices';

describe('tag choices', () => {
  it('every colour is a #rrggbb hex the backend accepts', () => {
    expect(TAG_COLORS.length).toBeGreaterThan(0);
    for (const color of TAG_COLORS) expect(color).toMatch(/^#[0-9a-fA-F]{6}$/);
  });

  it('offers twenty colours: the first ten, then a second row, all distinct', () => {
    expect(TAG_COLORS.slice(10)).toEqual([
      '#2f6b4f',
      '#34507a',
      '#7d8a3a',
      '#b5952a',
      '#9e3550',
      '#5d5fb3',
      '#7a5a44',
      '#d4762c',
      '#3a8fc9',
      '#c2577f',
    ]);
    expect(TAG_COLORS[0]).toBe('#3f8676');
    expect(new Set(TAG_COLORS).size).toBe(TAG_COLORS.length);
  });

  it('every icon is a Material Symbol name the backend accepts', () => {
    expect(TAG_ICONS.length).toBeGreaterThan(0);
    for (const index of TAG_ICONS) expect(index).toMatch(/^[a-z0-9_]+$/);
  });

  it('has no duplicate icons', () => {
    expect(new Set(TAG_ICONS).size).toBe(TAG_ICONS.length);
  });
});

describe('icon groups', () => {
  const names = ICON_GROUPS.flatMap((group) => group.icons);

  it('holds the 462 agreed icons in 16 groups', () => {
    expect(ICON_GROUPS).toHaveLength(16);
    expect(names).toHaveLength(462);
  });

  it('starts with the general group and ends with time and alerts', () => {
    expect(ICON_GROUPS[0].icons.slice(0, 3)).toEqual(['label', 'tag', 'bookmark']);
    expect(ICON_GROUPS.at(-1)?.icons.at(-1)).toBe('skull');
  });

  it('every icon is a Material Symbol name the backend accepts', () => {
    for (const name of names) expect(name).toMatch(/^[a-z0-9_]+$/);
  });

  it('lists no icon twice', () => {
    expect(new Set(names).size).toBe(names.length);
  });

  it('includes every curated picker icon', () => {
    expect(TAG_ICONS.filter((name) => !names.includes(name))).toEqual([]);
  });
});

describe('picker icons', () => {
  it('are the 17 agreed icons, in order', () => {
    expect(TAG_ICONS).toEqual([
      'label',
      'tag',
      'bookmark',
      'folder',
      'flag',
      'star',
      'favorite',
      'rss_feed',
      'newspaper',
      'podcasts',
      'movie',
      'code',
      'science',
      'work',
      'sports_soccer',
      'restaurant',
      'flight',
    ]);
  });
});
