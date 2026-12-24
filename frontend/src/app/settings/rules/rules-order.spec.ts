import { sortRules } from './rules-order';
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
    const sorted = sortRules([rule('Équipe'), rule('banana'), rule('Apple')], 'name', collator);

    expect(names(sorted)).toEqual(['Apple', 'banana', 'Équipe']);
  });

  it('puts the most matches first, a rule still matching as 0, ties by name', () => {
    const sorted = sortRules(
      [rule('b', 3), rule('a', 3), rule('z', 9), rule('m', 5, true)],
      'matches',
      collator,
    );

    expect(names(sorted)).toEqual(['z', 'a', 'b', 'm']);
  });

  it.each(['name', 'matches'] as const)('orders rules alike in %s by age', (by) => {
    const older = { ...rule('crypto'), id: 1 };
    const newer = { ...rule('crypto'), id: 2 };

    expect(sortRules([newer, older], by, collator)).toEqual([older, newer]);
    expect(sortRules([older, newer], by, collator)).toEqual([older, newer]);
  });

  it('leaves its input untouched', () => {
    const input = [rule('b'), rule('a')];

    sortRules(input, 'name', collator);

    expect(names(input)).toEqual(['b', 'a']);
  });
});
