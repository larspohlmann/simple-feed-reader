import { DEFAULT_ORDER, nextOrder, sortRules } from './rules-order';
import { RuleDto } from './rules-api';

const collator = new Intl.Collator('en', { sensitivity: 'base', numeric: true });
const rule = (term: string, matchCount = 0, matching = false): RuleDto => ({
  id: matchCount * 100 + term.length,
  kind: 'words',
  term,
  action: { type: 'mute' },
  matchCount,
  allFeeds: true,
  subscriptionIds: [],
  matching,
});
const names = (rules: RuleDto[]): string[] => rules.map((entry) => entry.term);

describe('sortRules', () => {
  it('orders names as a reader would, ignoring case and accents', () => {
    const sorted = sortRules(
      [rule('Équipe'), rule('banana'), rule('Apple')],
      DEFAULT_ORDER,
      collator,
    );

    expect(names(sorted)).toEqual(['Apple', 'banana', 'Équipe']);
  });

  it('reverses names when descending', () => {
    const sorted = sortRules(
      [rule('banana'), rule('Apple'), rule('cherry')],
      { by: 'name', descending: true },
      collator,
    );

    expect(names(sorted)).toEqual(['cherry', 'banana', 'Apple']);
  });

  it('puts the most matches first, a rule still matching as 0, ties by name', () => {
    const sorted = sortRules(
      [rule('b', 3), rule('a', 3), rule('z', 9), rule('m', 5, true)],
      { by: 'matches', descending: true },
      collator,
    );

    expect(names(sorted)).toEqual(['z', 'a', 'b', 'm']);
  });

  it('keeps ties in name order when fewest first', () => {
    const sorted = sortRules(
      [rule('b', 3), rule('a', 3), rule('z', 9), rule('m', 5, true)],
      { by: 'matches', descending: false },
      collator,
    );

    expect(names(sorted)).toEqual(['m', 'a', 'b', 'z']);
  });

  it('leaves its input untouched', () => {
    const input = [rule('b'), rule('a')];

    sortRules(input, DEFAULT_ORDER, collator);

    expect(names(input)).toEqual(['b', 'a']);
  });
});

describe('nextOrder', () => {
  it('flips the active key and starts the other at its default', () => {
    expect(nextOrder(DEFAULT_ORDER, 'name')).toEqual({ by: 'name', descending: true });
    expect(nextOrder(DEFAULT_ORDER, 'matches')).toEqual({ by: 'matches', descending: true });
    expect(nextOrder({ by: 'matches', descending: true }, 'matches')).toEqual({
      by: 'matches',
      descending: false,
    });
    expect(nextOrder({ by: 'matches', descending: false }, 'name')).toEqual(DEFAULT_ORDER);
  });
});
