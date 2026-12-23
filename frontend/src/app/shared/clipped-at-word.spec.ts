import { clippedAtWord } from './clipped-at-word';

describe('clippedAtWord', () => {
  it('clips at the last space before the limit', () => {
    expect(clippedAtWord('one two three', 9)).toBe('one two…');
    expect(clippedAtWord('one two', 9)).toBe('one two');
  });

  it('cuts inside a word that has no space before the limit', () => {
    expect(clippedAtWord('unbreakable', 6)).toBe('unbre…');
  });
});
