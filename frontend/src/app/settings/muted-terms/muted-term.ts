/** What a muted term matches (#2649): words in a post, the account that wrote it, its whole title (#2671), or one of its categories (#2745). */
export type MutedTermKind = 'words' | 'account' | 'title' | 'category';

/** A muted term as a reason line names it. */
export interface MutedTermLabel {
  kind: MutedTermKind;
  term: string;
}
