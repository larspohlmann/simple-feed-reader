/** What a rule matches (#2649): words in a post, the account that wrote it, its whole title (#2671), or one of its categories (#2745). */
export type RuleKind = 'words' | 'account' | 'title' | 'category';

export interface RuleCondition {
  kind: RuleKind;
  term: string;
}

export type RuleAction = { type: 'mute' } | { type: 'label'; labelId: number };
