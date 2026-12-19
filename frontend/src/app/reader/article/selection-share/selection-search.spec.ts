import { SEARCH_MAX_WORDS, parseSelectionSearch } from './selection-search';

describe('parseSelectionSearch', () => {
  it('reads one word as a whole-word search', () => {
    expect(parseSelectionSearch('only')?.query).toBe('only ');
  });

  it('keeps the cleaned words to show next to the query', () => {
    expect(parseSelectionSearch('“seven”\ncombinations.')).toEqual({
      words: 'seven combinations',
      query: '"seven combinations"',
    });
    expect(parseSelectionSearch('only')).toEqual({ words: 'only', query: 'only ' });
  });

  it('reads several words as a quoted phrase', () => {
    expect(parseSelectionSearch('only need')?.query).toBe('"only need"');
  });

  it('accepts exactly the maximum number of words', () => {
    expect(SEARCH_MAX_WORDS).toBe(10);
    expect(parseSelectionSearch('one two three four five six seven eight nine ten')?.query).toBe(
      '"one two three four five six seven eight nine ten"',
    );
  });

  it('refuses one word more than the maximum', () => {
    expect(
      parseSelectionSearch('one two three four five six seven eight nine ten eleven'),
    ).toBeNull();
  });

  it('refuses a term too short to search on', () => {
    expect(parseSelectionSearch('EU')).toBeNull();
    expect(parseSelectionSearch('36')).toBeNull();
  });

  it('drops punctuation at the edges of the selection', () => {
    expect(parseSelectionSearch('try.')?.query).toBe('try ');
    expect(parseSelectionSearch('(Hint:')?.query).toBe('Hint ');
    expect(parseSelectionSearch('to try,')?.query).toBe('"to try"');
  });

  it('keeps punctuation inside the selection', () => {
    expect(parseSelectionSearch('Here’s one')?.query).toBe('"Here’s one"');
  });

  it('removes quote characters', () => {
    expect(parseSelectionSearch('“seven” combinations')?.query).toBe('"seven combinations"');
  });

  it('joins words across line breaks with one space', () => {
    expect(parseSelectionSearch('seven\ncombinations')?.query).toBe('"seven combinations"');
  });

  it('refuses an empty or punctuation-only selection', () => {
    expect(parseSelectionSearch('')).toBeNull();
    expect(parseSelectionSearch('…')).toBeNull();
  });
});
