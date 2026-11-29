/** What a muted term matches (#2649): words in a post, or the account that wrote it. */
export type MutedTermKind = 'words' | 'account';

/** A muted term as a reason line names it. */
export interface MutedTermLabel {
  kind: MutedTermKind;
  term: string;
}
