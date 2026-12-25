import { aRule } from '../../../testing/rule-testing';
import { buildNameCollator } from './name-collator';
import { DEFAULT_ORDER, RulesOrder, nextOrder, sortRules } from './rules-order';
import { RuleDto } from './rules-api';

const collator = buildNameCollator('en');
const rule = (term: string, matchCount = 0, matching = false): RuleDto =>
  aRule({ id: matchCount * 100 + term.length, term, matchCount, matching });
const MOST_MATCHES: RulesOrder = { by: 'matches', descending: true };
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

  it('puts the most matches first, a rule still matching as 0, ties by name', () => {
    const sorted = sortRules(
      [rule('b', 3), rule('a', 3), rule('z', 9), rule('m', 5, true)],
      MOST_MATCHES,
      collator,
    );

    expect(names(sorted)).toEqual(['z', 'a', 'b', 'm']);
  });

  it('reverses names, and matches with their ties still from A to Z', () => {
    const rules = [rule('b', 3), rule('a', 3), rule('z', 9)];

    expect(names(sortRules(rules, { by: 'name', descending: true }, collator))).toEqual([
      'z',
      'b',
      'a',
    ]);
    expect(names(sortRules(rules, { by: 'matches', descending: false }, collator))).toEqual([
      'a',
      'b',
      'z',
    ]);
  });

  it.each<RulesOrder>([
    { by: 'name', descending: false },
    { by: 'name', descending: true },
    { by: 'matches', descending: false },
    { by: 'matches', descending: true },
  ])('orders rules alike in $by by age, descending: $descending', (order) => {
    const older = { ...rule('crypto'), id: 1 };
    const newer = { ...rule('crypto'), id: 2 };

    expect(sortRules([newer, older], order, collator)).toEqual([older, newer]);
    expect(sortRules([older, newer], order, collator)).toEqual([older, newer]);
  });

  it('leaves its input untouched', () => {
    const input = [rule('b'), rule('a')];

    sortRules(input, DEFAULT_ORDER, collator);

    expect(names(input)).toEqual(['b', 'a']);
  });
});

describe('nextOrder', () => {
  it('starts names at A and matches at the most, and reverses on a second pick', () => {
    const matches = nextOrder(DEFAULT_ORDER, 'matches');

    expect(matches).toEqual(MOST_MATCHES);
    expect(nextOrder(matches, 'matches')).toEqual({ by: 'matches', descending: false });
    expect(nextOrder(matches, 'name')).toEqual(DEFAULT_ORDER);
    expect(nextOrder(DEFAULT_ORDER, 'name')).toEqual({ by: 'name', descending: true });
  });
});
