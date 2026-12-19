import { isSearchableTerm } from '../../query/search-term';
import { wordsOf } from './selection-text';

export const SEARCH_MAX_WORDS = 10;

const DOUBLE_QUOTES = /["“”„]/g;
const EDGE_NON_WORD = /^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu;

export function searchTermFor(text: string): string | null {
  const words = wordsOf(text.replace(DOUBLE_QUOTES, '').replace(EDGE_NON_WORD, ''));
  if (words.length === 0 || words.length > SEARCH_MAX_WORDS) return null;
  const term = words.length === 1 ? `${words[0]} ` : `"${words.join(' ')}"`;
  return isSearchableTerm(term) ? term : null;
}
