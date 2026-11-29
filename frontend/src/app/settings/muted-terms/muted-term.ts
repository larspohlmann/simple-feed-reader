/** What a muted term matches (#2649): words in a post, the account that wrote it, or its whole title (#2671). */
export type MutedTermKind = 'words' | 'account' | 'title';

/** A muted term as a reason line names it. */
export interface MutedTermLabel {
  kind: MutedTermKind;
  term: string;
}
