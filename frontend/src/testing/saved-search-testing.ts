import { SavedSearchDto } from '../app/reader/models';

export function savedSearch(overrides: Partial<SavedSearchDto> = {}): SavedSearchDto {
  return {
    id: 1,
    slug: '1-kubernetes',
    term: 'kubernetes',
    wholeWord: false,
    phrase: false,
    position: 0,
    unreadCount: 0,
    memberCount: 0,
    includeInDigest: false,
    ...overrides,
  };
}
