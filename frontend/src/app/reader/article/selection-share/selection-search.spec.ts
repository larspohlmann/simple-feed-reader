import { SEARCH_MAX_WORDS, searchTermFor } from './selection-search';

describe('searchTermFor', () => {
  it('reads one word as a whole-word search', () => {
    expect(searchTermFor('only')).toBe('only ');
  });

  it('reads several words as a quoted phrase', () => {
    expect(searchTermFor('only need')).toBe('"only need"');
  });

  it('accepts exactly the maximum number of words', () => {
    expect(SEARCH_MAX_WORDS).toBe(10);
    expect(searchTermFor('one two three four five six seven eight nine ten')).toBe(
      '"one two three four five six seven eight nine ten"',
    );
  });

  it('refuses one word more than the maximum', () => {
    expect(searchTermFor('one two three four five six seven eight nine ten eleven')).toBeNull();
  });

  it('refuses a term too short to search on', () => {
    expect(searchTermFor('EU')).toBeNull();
    expect(searchTermFor('36')).toBeNull();
  });

  it('drops punctuation at the edges of the selection', () => {
    expect(searchTermFor('try.')).toBe('try ');
    expect(searchTermFor('(Hint:')).toBe('Hint ');
    expect(searchTermFor('to try,')).toBe('"to try"');
  });

  it('keeps punctuation inside the selection', () => {
    expect(searchTermFor('Here’s one')).toBe('"Here’s one"');
  });

  it('removes quote characters', () => {
    expect(searchTermFor('“seven” combinations')).toBe('"seven combinations"');
  });

  it('joins words across line breaks with one space', () => {
    expect(searchTermFor('seven\ncombinations')).toBe('"seven combinations"');
  });

  it('refuses an empty or punctuation-only selection', () => {
    expect(searchTermFor('')).toBeNull();
    expect(searchTermFor('…')).toBeNull();
  });
});
