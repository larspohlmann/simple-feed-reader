import { RULE_KINDS, RulePreset } from './rule';
import { RuleDto } from './rules-api';

export const RULE_CARD_KEYS = [...RULE_KINDS, 'label'] as const;
export type RuleCardKey = (typeof RULE_CARD_KEYS)[number];
export const CARD_SYMBOLS: Record<RuleCardKey, string> = {
  words: 'notes',
  account: 'person_off',
  title: 'title',
  category: 'category',
  label: 'label',
};
export const NAMED_IN_CARD = 3;

export interface RuleCard {
  readonly key: RuleCardKey;
  readonly rules: readonly RuleDto[];
}

export function cardKeyOf(rule: Pick<RuleDto, 'kind' | 'action'>): RuleCardKey {
  return rule.action.type === 'label' ? 'label' : rule.kind;
}

export function groupIntoCards(rules: readonly RuleDto[]): RuleCard[] {
  return RULE_CARD_KEYS.map((key) => ({
    key,
    rules: rules.filter((rule) => cardKeyOf(rule) === key),
  })).filter((card) => card.rules.length > 0);
}

export function presetOf(key: RuleCardKey): RulePreset {
  return key === 'label'
    ? { kind: 'words', actionType: 'label' }
    : { kind: key, actionType: 'mute' };
}

export function countFinalMatches(rule: Pick<RuleDto, 'matching' | 'matchCount'>): number {
  return rule.matching ? 0 : rule.matchCount;
}

export function countMatches(rules: readonly RuleDto[]): number {
  return rules.reduce((total, rule) => total + countFinalMatches(rule), 0);
}

export function labelIdsOf(rules: readonly RuleDto[]): number[] {
  const labelIds = rules.flatMap((rule) =>
    rule.action.type === 'label' ? [rule.action.labelId] : [],
  );

  return [...new Set(labelIds)];
}
