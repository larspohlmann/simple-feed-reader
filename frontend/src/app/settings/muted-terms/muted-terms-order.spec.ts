import { DEFAULT_ORDER, nextOrder, sortTerms } from './muted-terms-order';
import { MutedTermDto } from './muted-terms-api';

const collator = new Intl.Collator('en', { sensitivity: 'base', numeric: true });
const term = (name: string, mutedCount = 0, backfilling = false): MutedTermDto => ({
  id: mutedCount * 100 + name.length,
  kind: 'words',
  term: name,
  mutedCount,
  allFeeds: true,
  subscriptionIds: [],
  backfilling,
});
const names = (terms: MutedTermDto[]): string[] => terms.map((entry) => entry.term);

describe('sortTerms', () => {
  it('orders names as a reader would, ignoring case and accents', () => {
    const sorted = sortTerms(
      [term('Équipe'), term('banana'), term('Apple')],
      DEFAULT_ORDER,
      collator,
    );

    expect(names(sorted)).toEqual(['Apple', 'banana', 'Équipe']);
  });

  it('reverses names when descending', () => {
    const sorted = sortTerms(
      [term('banana'), term('Apple'), term('cherry')],
      { by: 'name', descending: true },
      collator,
    );

    expect(names(sorted)).toEqual(['cherry', 'banana', 'Apple']);
  });

  it('puts the most hidden first, a matching term as 0, ties by name', () => {
    const sorted = sortTerms(
      [term('b', 3), term('a', 3), term('z', 9), term('m', 5, true)],
      { by: 'hidden', descending: true },
      collator,
    );

    expect(names(sorted)).toEqual(['z', 'a', 'b', 'm']);
  });

  it('keeps ties in name order when fewest first', () => {
    const sorted = sortTerms(
      [term('b', 3), term('a', 3), term('z', 9), term('m', 5, true)],
      { by: 'hidden', descending: false },
      collator,
    );

    expect(names(sorted)).toEqual(['m', 'a', 'b', 'z']);
  });

  it('leaves its input untouched', () => {
    const input = [term('b'), term('a')];

    sortTerms(input, DEFAULT_ORDER, collator);

    expect(names(input)).toEqual(['b', 'a']);
  });
});

describe('nextOrder', () => {
  it('flips the active key and starts the other at its default', () => {
    expect(nextOrder(DEFAULT_ORDER, 'name')).toEqual({ by: 'name', descending: true });
    expect(nextOrder(DEFAULT_ORDER, 'hidden')).toEqual({ by: 'hidden', descending: true });
    expect(nextOrder({ by: 'hidden', descending: true }, 'hidden')).toEqual({
      by: 'hidden',
      descending: false,
    });
    expect(nextOrder({ by: 'hidden', descending: false }, 'name')).toEqual(DEFAULT_ORDER);
  });
});
