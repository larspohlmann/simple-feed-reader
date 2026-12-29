import { aRule } from '../../../testing/rule-testing';
import { buildNameCollator } from './name-collator';
import { DEFAULT_ORDER, RULES_ORDERS, sortRules } from './rules-order';
import { RuleDto } from './rules-api';

const collator = buildNameCollator('en');
const rule = (term: string, matchCount = 0, matching = false): RuleDto =>
  aRule({ id: matchCount * 100 + term.length, term, matchCount, matching });
const names = (rules: RuleDto[]): string[] => rules.map((entry) => entry.term);

describe('sortRules', () => {
  it('orders names as a reader would, ignoring case and accents', () => {
    const sorted = sortRules(
      [rule('Équipe'), rule('banana'), rule('Apple')],
      'nameAscending',
      collator,
    );

    expect(names(sorted)).toEqual(['Apple', 'banana', 'Équipe']);
  });

  it('puts the most matches first, a rule still matching as 0, ties by name', () => {
    const sorted = sortRules(
      [rule('b', 3), rule('a', 3), rule('z', 9), rule('m', 5, true)],
      'matchesDescending',
      collator,
    );

    expect(names(sorted)).toEqual(['z', 'a', 'b', 'm']);
  });

  it('puts the newest rule first, by id', () => {
    const rules = [
      aRule({ id: 1, term: 'b' }),
      aRule({ id: 3, term: 'c' }),
      aRule({ id: 2, term: 'a' }),
    ];

    expect(names(sortRules(rules, 'newest', collator))).toEqual(['c', 'a', 'b']);
  });

  it('starts with the newest first, ahead of the four other orders', () => {
    expect(DEFAULT_ORDER).toBe('newest');
    expect(RULES_ORDERS[0]).toBe('newest');
    expect(RULES_ORDERS).toHaveLength(5);
  });

  it('reverses names, and matches with their ties still from A to Z', () => {
    const rules = [rule('b', 3), rule('a', 3), rule('z', 9)];

    expect(names(sortRules(rules, 'nameDescending', collator))).toEqual(['z', 'b', 'a']);
    expect(names(sortRules(rules, 'matchesAscending', collator))).toEqual(['a', 'b', 'z']);
  });

  it.each(RULES_ORDERS.filter((order) => order !== 'newest'))(
    'orders rules alike in %s by age',
    (order) => {
      const older = { ...rule('crypto'), id: 1 };
      const newer = { ...rule('crypto'), id: 2 };

      expect(sortRules([newer, older], order, collator)).toEqual([older, newer]);
      expect(sortRules([older, newer], order, collator)).toEqual([older, newer]);
    },
  );

  it('leaves its input untouched', () => {
    const input = [rule('b'), rule('a')];

    sortRules(input, 'nameAscending', collator);

    expect(names(input)).toEqual(['b', 'a']);
  });
});
