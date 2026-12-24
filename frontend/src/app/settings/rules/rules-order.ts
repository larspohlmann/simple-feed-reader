import { RuleDto } from './rules-api';

export type RulesSortKey = 'name' | 'matches';

/** Names run from A to Z, matches from the most to the fewest; rules alike in both by age. */
export function sortRules(
  rules: readonly RuleDto[],
  by: RulesSortKey,
  collator: Intl.Collator,
): RuleDto[] {
  const byName = (left: RuleDto, right: RuleDto): number =>
    collator.compare(left.term, right.term) || left.id - right.id;
  const matches = (rule: RuleDto): number => (rule.matching ? 0 : rule.matchCount);

  return [...rules].sort((left, right) =>
    by === 'name' ? byName(left, right) : matches(right) - matches(left) || byName(left, right),
  );
}
