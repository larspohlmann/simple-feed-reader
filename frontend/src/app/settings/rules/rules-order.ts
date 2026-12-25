import { RuleDto } from './rules-api';

export type RulesSortKey = 'name' | 'matches';

export interface RulesOrder {
  readonly by: RulesSortKey;
  readonly descending: boolean;
}

export const DEFAULT_ORDER: RulesOrder = { by: 'name', descending: false };

/** Names start at A, matches at the most; picking the current one again reverses it. */
export function nextOrder(current: RulesOrder, by: RulesSortKey): RulesOrder {
  if (current.by === by) return { by, descending: !current.descending };
  return { by, descending: by === 'matches' };
}

/** Ties go by name from A to Z, then by age, in either direction. */
export function sortRules<Rule extends RuleDto>(
  rules: readonly Rule[],
  order: RulesOrder,
  collator: Intl.Collator,
): Rule[] {
  const direction = order.descending ? -1 : 1;
  const byName = (left: RuleDto, right: RuleDto): number => collator.compare(left.term, right.term);
  const matches = (rule: RuleDto): number => (rule.matching ? 0 : rule.matchCount);
  const byOrder = (left: RuleDto, right: RuleDto): number =>
    direction * (order.by === 'name' ? byName(left, right) : matches(left) - matches(right));

  return [...rules].sort(
    (left, right) => byOrder(left, right) || byName(left, right) || left.id - right.id,
  );
}
