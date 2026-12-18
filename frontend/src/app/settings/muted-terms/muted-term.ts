import { Params } from '@angular/router';

/** What a muted term matches (#2649): words in a post, the account that wrote it, its whole title (#2671), or one of its categories (#2745). */
export type MutedTermKind = 'words' | 'account' | 'title' | 'category';

export const MUTED_TERM_KINDS: readonly MutedTermKind[] = ['words', 'account', 'title', 'category'];

export function kindFromParam(value: string | null): MutedTermKind {
  return MUTED_TERM_KINDS.find((kind) => kind === value) ?? 'words';
}

export function kindQueryParams(kind: MutedTermKind): Params {
  return kind === 'words' ? { kind: null } : { kind };
}

/** A muted term as a reason line names it. */
export interface MutedTermLabel {
  kind: MutedTermKind;
  term: string;
}
