import { isSearchableTerm } from '../../query/search-term';
import { wordsOf } from './selection-text';

export const SEARCH_MAX_WORDS = 10;

const DOUBLE_QUOTES = /["“”„]/g;
const EDGE_NON_WORD = /^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu;

/** A selection as a search: `words` to show, `query` to run (a whole word, or a quoted phrase). */
export interface SelectionSearch {
  readonly words: string;
  readonly query: string;
}

export function parseSelectionSearch(text: string): SelectionSearch | null {
  const words = wordsOf(text.replace(DOUBLE_QUOTES, '').replace(EDGE_NON_WORD, ''));
  if (words.length === 0 || words.length > SEARCH_MAX_WORDS) return null;
  const joined = words.join(' ');
  const query = words.length === 1 ? `${joined} ` : `"${joined}"`;
  return isSearchableTerm(query) ? { words: joined, query } : null;
}
