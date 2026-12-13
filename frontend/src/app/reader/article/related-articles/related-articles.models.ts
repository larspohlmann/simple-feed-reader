import { EntryDto } from '../../models';

export type RelatedTarget = { kind: 'entry'; id: number } | { kind: 'link'; url: string };

export interface RelatedArticlesPage {
  entries: EntryDto[];
  nextCursor: string | null;
  memberCount: number;
}
