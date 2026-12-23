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
  return listFromRoute(pathParams.get('savedSearch'), queryParams, context);
}

function listFromRoute(
  savedSearch: string | null,
  queryParams: ParamMap,
  context: ViewContext,
): ParsedRoute {
  if (savedSearch === null) return selectionFromParams(queryParams, context);
  const id = entryIdFromParam(savedSearch);
  return {
    // A slug with no leading id (`all`, or a hand-edited URL) has no single search to open,
    // so fall back to the combined view rather than fetching the plain list.
    selection:
      id === null
        ? { kind: 'saved-searches', unread: false }
        : { kind: 'saved-search', id, unread: false },
    // The entry overlay composes on top of a saved-search path, so a merged
    // `?entry=` must still open the article rather than being dropped here.
    entryId: entryIdFromParam(queryParams.get('entry')),
    storyId: null,
    urlCorrection: null,
  };
}

/** A story's list lies over the list the query names, as an article does (#2329), a saved search included (#3205); a
 *  path naming no story opens that list alone. */
function storyFromRoute(story: string, queryParams: ParamMap, context: ViewContext): ParsedRoute {
  const beneath = listFromRoute(queryParams.get('savedSearch'), queryParams, context);
  return { ...beneath, storyId: entryIdFromParam(story) };
}
