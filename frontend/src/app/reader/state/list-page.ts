import { EntriesPage } from '../models';
import { StoryPageDto } from '../trending/trending.models';
import { ListItem } from './list-item';
import { ListDebug } from './list-debug';

export interface ListPage extends Partial<
  Pick<
    StoryPageDto,
    'story' | 'memberCount' | 'unreadCount' | 'unreadEntryIds' | 'lastOpenedAt' | 'newEntryIds'
  >
> {
  items: ListItem[];
  nextCursor: string | null;
  matchedWords?: EntriesPage['matchedWords'];
  /** Set only by `GET /api/entries`, and null there for an account the debug setting leaves out. */
  debug?: ListDebug | null;
}

export function listPageOf(page: EntriesPage | StoryPageDto): ListPage {
  const { entries, ...rest } = page;
  return { ...rest, items: entries };
}
