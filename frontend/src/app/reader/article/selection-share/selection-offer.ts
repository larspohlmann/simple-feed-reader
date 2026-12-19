import { SelectedQuote } from './selected-quote';
import { SelectionSearch } from './selection-search';

/** What a selection in the article body offers: a quote from three words on, a search up to ten. */
export interface SelectionOffer {
  readonly quote: SelectedQuote | null;
  readonly search: SelectionSearch | null;
}
