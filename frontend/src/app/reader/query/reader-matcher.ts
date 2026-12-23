import { ParamMap, UrlMatchResult, UrlSegment } from '@angular/router';
import { ParsedRoute, ViewContext, selectionFromParams } from './selection-params';
import { entryIdFromParam } from './slug';

/**
 * Owns the root URL, the saved-search paths and the Trending story paths through one route config, so the
 * shell is never torn down moving between a list and a saved search or a story.
 */
export function readerMatcher(segments: UrlSegment[]): UrlMatchResult | null {
  if (segments.length === 0) {
    return { consumed: [] };
  }
  if (segments.length !== 3) return null;
  if (segments[0].path === 'searches' && segments[1].path === 'saved') {
    return { consumed: segments, posParams: { savedSearch: segments[2] } };
  }
  if (segments[0].path === 'trending' && segments[1].path === 'stories') {
    return { consumed: segments, posParams: { story: segments[2] } };
  }
  return null;
}

export function selectionFromRoute(
  pathParams: ParamMap,
  queryParams: ParamMap,
  context: ViewContext,
): ParsedRoute {
  const story = pathParams.get('story');
  if (story !== null) return storyFromRoute(story, queryParams, context);
  const savedSearch = pathParams.get('savedSearch');
  return savedSearch === null
    ? selectionFromParams(queryParams, context)
    : savedSearchFromSlug(savedSearch, queryParams);
}

function savedSearchFromSlug(slug: string, queryParams: ParamMap): ParsedRoute {
  // The entry overlay composes on top of a saved-search path, so a merged
  // `?entry=` must still open the article rather than being dropped here.
  const entryId = entryIdFromParam(queryParams.get('entry'));
  const id = entryIdFromParam(slug);
  // A slug with no leading id (hand-edited URL) has no single search to open,
  // so fall back to the combined view rather than fetching the plain list.
  if (slug === 'all' || id === null) {
    return {
      selection: { kind: 'saved-searches', unread: false },
      entryId,
      storyId: null,
      urlCorrection: null,
    };
  }
  return {
    selection: { kind: 'saved-search', id, unread: false },
    entryId,
    storyId: null,
    urlCorrection: null,
  };
}

/** A story's list lies over the list the query names, as an article does (#2329), a saved search included (#3205); a
 *  path naming no story opens that list alone. */
function storyFromRoute(story: string, queryParams: ParamMap, context: ViewContext): ParsedRoute {
  const savedSearch = queryParams.get('savedSearch');
  const beneath =
    savedSearch === null
      ? selectionFromParams(queryParams, context)
      : savedSearchFromSlug(savedSearch, queryParams);
  return { ...beneath, storyId: entryIdFromParam(story) };
}
