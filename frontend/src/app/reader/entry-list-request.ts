import { HttpParams } from '@angular/common/http';
import { EntryQuery } from './models';

/** Which entries endpoint a list query reads, and what it adds to the page params. */
export function listRequest(
  query: EntryQuery,
  page: HttpParams,
): { path: string; params: HttpParams } {
  if (query.storyId != null) {
    return { path: `/trending-stories/${query.storyId}`, params: page };
  }
  if (query.savedSearchId != null) {
    return { path: `/saved-searches/${query.savedSearchId}`, params: page };
  }
  if (query.q) return { path: '/search', params: page.set('q', query.q) };
  if (query.view === 'your-stream') return { path: '/your-stream', params: page };
  if (query.view === 'saved-searches') return { path: '/saved-searches', params: page };
  return { path: '', params: mainListParams(query, page) };
}

/** The main list's view and the feeds it is narrowed to, beside the page params. */
function mainListParams(query: EntryQuery, params: HttpParams): HttpParams {
  let listParams = params.set('view', query.view);
  if (query.subscription != null) listParams = listParams.set('subscription', query.subscription);
  if (query.tag != null) listParams = listParams.set('tag', query.tag);
  if (query.network != null) listParams = listParams.set('network', query.network);
  if (query.feedKind != null) listParams = listParams.set('feedKind', query.feedKind);
  if (query.group != null) listParams = listParams.set('group', query.group);
  if (query.label != null) listParams = listParams.set('label', query.label);
  if (query.muted) listParams = listParams.set('muted', '1');
  if (query.mutedTerm != null) listParams = listParams.set('mutedTerm', query.mutedTerm);
  return listParams;
}
