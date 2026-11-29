import { ParamMap, Params, convertToParamMap } from '@angular/router';
import { LabelFilter } from '../labels/labels.models';
import { TrendingWindow } from '../trending/trending.models';
import { isFeedGroupName } from '../../core/feed-group';
import { entryIdFromParam } from './slug';
import { isSearchableTerm, normalizeSearchInput } from './search-term';
import { isTrendingWindow } from '../trending/trending-window';
import {
  SocialNetworkName,
  isNetworkFeedKind,
  isSocialNetworkName,
} from '../../core/social-network';
import { Selection, SelectionOf } from './query';

/** Every query parameter that names which list is on screen. A navigation that
 *  changes the list must clear all of them — `selectionFromParams` gives `q`
 *  priority, so a leftover `q` the caller forgot to null strands the user (#408). */
const SELECTION_PARAM_NAMES = [
  'view',
  'tag',
  'network',
  'feedKind',
  'group',
  'subscription',
  'entry',
  'link',
  'muted',
  'mutedTerm',
  'q',
  'window',
  'label',
] as const;

type SelectionParamName = (typeof SELECTION_PARAM_NAMES)[number];

/** The only way `selectionFromParams` may pull a selection-identity value
 *  out of the URL. Its parameter type is `SelectionParamName`, so this is
 *  where the compile error in the comment above actually fires. */
function selectionParam(paramMap: ParamMap, name: SelectionParamName): string | null {
  return paramMap.get(name);
}

type SelectionParamValue = string | number | null;
export type SelectionParams = Record<SelectionParamName, SelectionParamValue>;

/** Results handed out by `selectionQueryParams`, keyed by the argument that
 *  produced them. Most callers are `[queryParams]` template bindings (one per
 *  sidebar feed/tag/pill); Angular caches a literal object in a binding but not
 *  a function call's result, so without this each change-detection pass
 *  allocated a fresh object and `RouterLink` rebuilt its href every scroll
 *  frame. Arguments are drawn from a bounded set, so caching on the argument
 *  returns a stable reference and the link work happens once. */
const selectionParamsCache = new Map<string, SelectionParams>();

/** Build a `[queryParams]` object that selects exactly one list: the given
 *  params are set, every other vocabulary name is nulled — a new vocabulary
 *  entry only needs adding here, not at every call site. The returned object is
 *  shared between equal-argument callers and must be treated read-only. */
export function selectionQueryParams(set: Partial<SelectionParams>): SelectionParams {
  const key = JSON.stringify(SELECTION_PARAM_NAMES.map((name) => set[name] ?? null));
  const cached = selectionParamsCache.get(key);
  if (cached !== undefined) return cached;

  const cleared = Object.fromEntries(
    SELECTION_PARAM_NAMES.map((name) => [name, null]),
  ) as SelectionParams;
  const params = { ...cleared, ...set };
  // A search term is unbounded — one distinct key per term the user tries —
  // and that call site is a single navigation rather than a template binding,
  // so it gains nothing from the cache and must not be allowed to grow it.
  if (set.q == null) selectionParamsCache.set(key, params);

  return params;
}

/** What the account brings to reading a URL: whether it offers Trending (D39), and the window a Trending link that
 *  names none opens (D40). */
export interface ViewContext {
  trending: boolean;
  trendingWindow: TrendingWindow;
}

/** What a URL names, and how the URL must change to say the same; null when it already does. */
export interface ParsedRoute {
  selection: Selection;
  entryId: number | null;
  /** A Trending story whose list lies over `selection` (#2329). */
  storyId: number | null;
  /** What the mutes hide, open over the list (#2649); the list beneath keeps its selection. */
  muted: boolean;
  /** The one term the muted layer narrows to, from a Settings row's hidden count; null shows every term's. */
  mutedTerm: number | null;
  urlCorrection: Params | null;
}

type ParsedView = Omit<ParsedRoute, 'entryId' | 'storyId' | 'muted' | 'mutedTerm'>;

/** The muted layer a URL opens (#2649). */
export function mutedLayerFromParams(paramMap: ParamMap): Pick<ParsedRoute, 'muted' | 'mutedTerm'> {
  return {
    muted: selectionParam(paramMap, 'muted') === '1',
    mutedTerm: posInt(selectionParam(paramMap, 'mutedTerm')),
  };
}

export function selectionFromParams(paramMap: ParamMap, context: ViewContext): ParsedRoute {
  // The entry param is an id or an id-prefixed slug ("514-some-title").
  const entryId = entryIdFromParam(selectionParam(paramMap, 'entry'));
  const mutedLayer = mutedLayerFromParams(paramMap);

  // Not a plain trim(): a trailing space is the whole-word-match signal (#408
  // follow-up) and must survive into `Selection.term`, so only MEANINGLESS
  // whitespace — leading, and collapsed runs between terms — is removed here.
  const term = normalizeSearchInput(selectionParam(paramMap, 'q') ?? '');
  if (isSearchableTerm(term)) {
    // A `?q=` search is its own view over every subscription, so a tag or feed
    // parameter left in the URL by hand is ignored rather than combined.
    const selection: Selection = { kind: 'search', unread: false, term };
    return { selection, entryId, storyId: null, ...mutedLayer, urlCorrection: null };
  }

  return { ...viewFromParams(paramMap, context), entryId, storyId: null, ...mutedLayer };
}

/** The views of entry states: no feed, no unread switch. */
const STATE_VIEWS = ['favorites', 'kept', 'shared', 'liked', 'viewed'] as const;

/** The state views a label narrows. */
const LABELLED_VIEWS = ['favorites', 'kept'] as const;

/** The views that name no feed but take the unread switch. */
const FILTERED_VIEWS = ['for-you', 'your-stream', 'saved-searches'] as const;

function isViewIn<View extends string>(views: readonly View[], view: string | null): view is View {
  return (views as readonly (string | null)[]).includes(view);
}

function viewFromParams(paramMap: ParamMap, context: ViewContext): ParsedView {
  const view = selectionParam(paramMap, 'view');
  if (view === 'notifications') return notificationsFromParams(paramMap);
  if (view === 'trending') return trendingFromParams(paramMap, context);
  if (isViewIn(LABELLED_VIEWS, view)) {
    return { selection: labelledSelection(view, paramMap), urlCorrection: null };
  }
  if (isViewIn(STATE_VIEWS, view)) return { selection: { kind: view }, urlCorrection: null };
  if (isViewIn(FILTERED_VIEWS, view)) {
    return { selection: { kind: view, unread: false }, urlCorrection: null };
  }
  return { selection: feedScopedSelection(paramMap), urlCorrection: null };
}

function labelledSelection(kind: (typeof LABELLED_VIEWS)[number], paramMap: ParamMap): Selection {
  const label = labelFilter(selectionParam(paramMap, 'label'));
  return label === null ? { kind } : { kind, label };
}

function labelFilter(value: string | null): LabelFilter | null {
  return value === 'unlabeled' ? value : posInt(value);
}

function notificationsFromParams(paramMap: ParamMap): ParsedView {
  const network = selectionParam(paramMap, 'network');
  if (!isSocialNetworkName(network)) {
    return { selection: feedScopedSelection(paramMap), urlCorrection: null };
  }
  return { selection: { kind: 'notifications', network }, urlCorrection: null };
}

/** Switched off, Trending opens All items, as an unknown view does, and leaves the URL. A URL naming no window
 *  (or an unknown one) opens the account's window and gains it. */
function trendingFromParams(paramMap: ParamMap, context: ViewContext): ParsedView {
  if (!context.trending) {
    return {
      selection: feedScopedSelection(paramMap),
      urlCorrection: { view: null, window: null },
    };
  }
  const named = selectionParam(paramMap, 'window');
  const window = isTrendingWindow(named) ? named : context.trendingWindow;
  return {
    selection: { kind: 'trending', window },
    urlCorrection: named === window ? null : { window },
  };
}

/** The lists drawn from feeds: one subscription, a tag, a network's feeds, a feed group, or all of them. */
function feedScopedSelection(paramMap: ParamMap): Selection {
  const subscription = posInt(selectionParam(paramMap, 'subscription'));
  if (subscription != null) return { kind: 'subscription', id: subscription, unread: false };
  const tag = posInt(selectionParam(paramMap, 'tag'));
  if (tag != null) return { kind: 'tag', id: tag, unread: false };
  const network = selectionParam(paramMap, 'network');
  if (isSocialNetworkName(network))
    return networkSelection(network, selectionParam(paramMap, 'feedKind'));
  const group = selectionParam(paramMap, 'group');
  if (isFeedGroupName(group)) return { kind: 'group', unread: false, group };
  return { kind: 'all', unread: false };
}

function networkSelection(network: SocialNetworkName, feedKind: string | null): Selection {
  const selection: SelectionOf<'network'> = { kind: 'network', unread: false, network };
  return isNetworkFeedKind(feedKind) ? { ...selection, feedKind } : selection;
}

/** The list a URL names with any search set aside: the list a search is layered
 *  over, and the one that clearing the search returns to. `selectionFromParams`
 *  gives a searchable `q` priority, so the covered list is invisible in the
 *  resulting selection even though the URL still carries it (#542). */
export function listSelectionFrom(params: Params, context: ViewContext): Selection {
  return selectionFromParams(convertToParamMap({ ...params, q: null }), context).selection;
}

function posInt(value: string | null): number | null {
  if (value == null) return null;
  const parsed = Number(value);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
}
