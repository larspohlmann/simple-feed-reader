import { RuleDto } from './rules-api';

export type RulesSortKey = 'name' | 'matches';

export interface RulesOrder {
  readonly by: RulesSortKey;
  readonly descending: boolean;
}

export const DEFAULT_ORDER: RulesOrder = { by: 'name', descending: false };

export function nextOrder(current: RulesOrder, by: RulesSortKey): RulesOrder {
  if (current.by === by) return { by, descending: !current.descending };
  return by === 'name' ? DEFAULT_ORDER : { by, descending: true };
}

export function sortRules(
  rules: readonly RuleDto[],
  order: RulesOrder,
  collator: Intl.Collator,
): RuleDto[] {
  const direction = order.descending ? -1 : 1;
  const byName = (left: RuleDto, right: RuleDto): number => collator.compare(left.term, right.term);
  const matches = (rule: RuleDto): number => (rule.matching ? 0 : rule.matchCount);

  return [...rules].sort((left, right) =>
    order.by === 'name'
      ? direction * byName(left, right)
      : direction * (matches(left) - matches(right)) || byName(left, right),
  );
}
