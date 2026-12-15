import { EntryDto } from '../../models';
import { StoryRef } from '../../trending/trending.models';

export type RelatedTarget = { kind: 'entry'; id: number } | { kind: 'link'; url: string };

export interface RelatedArticlesPage {
  entries: EntryDto[];
  nextCursor: string | null;
  memberCount: number;
  story: StoryRef | null;
}
