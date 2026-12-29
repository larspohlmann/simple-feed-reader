import { RuleDto } from './rules-api';

export const RULES_ORDERS = [
  'newest',
  'nameAscending',
  'nameDescending',
  'matchesDescending',
  'matchesAscending',
] as const;
export type RulesOrder = (typeof RULES_ORDERS)[number];
export const DEFAULT_ORDER: RulesOrder = 'nameAscending';

/** Ties go by name from A to Z, then by age, in every order. */
export function sortRules<Rule extends RuleDto>(
  rules: readonly Rule[],
  order: RulesOrder,
  collator: Intl.Collator,
): Rule[] {
  const byName = (left: RuleDto, right: RuleDto): number => collator.compare(left.term, right.term);
  const matches = (rule: RuleDto): number => (rule.matching ? 0 : rule.matchCount);
  const byMatches = (left: RuleDto, right: RuleDto): number => matches(left) - matches(right);
  const comparators: Record<RulesOrder, (left: RuleDto, right: RuleDto) => number> = {
    newest: (left, right) => right.id - left.id,
    nameAscending: byName,
    nameDescending: (left, right) => byName(right, left),
    matchesDescending: (left, right) => byMatches(right, left),
    matchesAscending: byMatches,
  };

  return [...rules].sort(
    (left, right) => comparators[order](left, right) || byName(left, right) || left.id - right.id,
  );
}
