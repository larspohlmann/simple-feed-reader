/** What a rule matches (#2649): words in a post, the account that wrote it, its whole title (#2671), or one of its categories (#2745). */
export const RULE_KINDS = ['words', 'account', 'title', 'category'] as const;
export type RuleKind = (typeof RULE_KINDS)[number];

export interface RuleCondition {
  kind: RuleKind;
  term: string;
}

export const RULE_ACTION_TYPES = ['mute', 'label'] as const;
export type RuleActionType = (typeof RULE_ACTION_TYPES)[number];
export const ACTION_SYMBOLS: Record<RuleActionType, string> = {
  mute: 'visibility_off',
  label: 'label',
};
export interface LabelAction {
  type: 'label';
  labelId: number;
}
export type RuleAction = { type: 'mute' } | LabelAction;

export interface RulePreset {
  readonly kind: RuleKind;
  readonly actionType: RuleActionType;
}
