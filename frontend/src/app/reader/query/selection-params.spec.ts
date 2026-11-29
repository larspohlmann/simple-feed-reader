import { convertToParamMap } from '@angular/router';
import { isFeedList, isUnreadOnly, listOrderKey, sameSelection, type Selection } from './query';
import {
  listSelectionFrom,
  selectionFromParams,
  selectionQueryParams,
  type ViewContext,
} from './selection-params';
import { queryFromSelection } from './entry-query';
import { markReadTarget } from './mark-read-target';
import { selectionFromRoute } from './reader-matcher';

const pm = (params: Record<string, string>) => convertToParamMap(params);

/** An account that offers Trending and stored no window. */
const ON: ViewContext = { trending: true, trendingWindow: 'day' };

describe('selectionFromParams', () => {
  it('defaults to all-items, showing everything', () => {
    const { selection, entryId } = selectionFromParams(pm({}), ON);
    expect(selection).toEqual({ kind: 'all', unread: false });
    expect(entryId).toBeNull();
  });
  it('ignores an unread parameter — the filter lives in localStorage (#1126)', () => {
    expect(isUnreadOnly(selectionFromParams(pm({ unread: '1' }), ON).selection)).toBe(false);
    expect(
      isUnreadOnly(selectionFromParams(pm({ view: 'for-you', unread: '1' }), ON).selection),
    ).toBe(false);
  });
  it('reads a subscription selection and open entry', () => {
    const { selection, entryId } = selectionFromParams(pm({ subscription: '7', entry: '42' }), ON);
    expect(selection).toEqual({ kind: 'subscription', id: 7, unread: false });
    expect(entryId).toBe(42);
  });
  it("reads a network's combined view", () => {
    expect(selectionFromParams(pm({ network: 'mastodon' }), ON).selection).toEqual({
      kind: 'network',
      unread: false,
      network: 'mastodon',
    });
  });
  it("reads a feed group's combined view", () => {
    expect(selectionFromParams(pm({ group: 'tags' }), ON).selection).toEqual({
      kind: 'group',
      unread: false,
      group: 'tags',
    });
  });
  it('ignores a feed group it does not know', () => {
    expect(selectionFromParams(pm({ group: 'folders' }), ON).selection.kind).toBe('all');
  });
  it("maps a feed group's view through the unread toggle", () => {
    expect(queryFromSelection({ kind: 'group', unread: true, group: 'feeds' })).toEqual({
      view: 'unread',
      group: 'feeds',
    });
  });
  it('marks a feed group read by its name', () => {
    expect(markReadTarget({ kind: 'group', unread: false, group: 'tags' })).toEqual({
      scope: 'group',
      group: 'tags',
    });
  });
  it('tells the two feed groups apart', () => {
    const tags: Selection = { kind: 'group', unread: false, group: 'tags' };
    expect(sameSelection(tags, { ...tags, group: 'feeds' })).toBe(false);
    expect(listOrderKey(tags)).toBe('group:tags');
    expect(isFeedList(tags)).toBe(true);
  });
  it('ignores a network it does not know', () => {
    expect(selectionFromParams(pm({ network: 'myspace' }), ON).selection.kind).toBe('all');
  });
  it('reads a tag selection', () => {
    expect(selectionFromParams(pm({ tag: '3' }), ON).selection).toEqual({
      kind: 'tag',
      id: 3,
      unread: false,
    });
  });
  it('reads favorites/kept', () => {
    expect(selectionFromParams(pm({ view: 'favorites' }), ON).selection).toEqual({
      kind: 'favorites',
    });
    expect(selectionFromParams(pm({ view: 'kept' }), ON).selection.kind).toBe('kept');
  });
  it('reads the label a favorites or kept list is narrowed to (#2581)', () => {
    expect(selectionFromParams(pm({ view: 'kept', label: 'unlabeled' }), ON).selection).toEqual({
      kind: 'kept',
      label: 'unlabeled',
    });
    expect(selectionFromParams(pm({ view: 'favorites', label: '3' }), ON).selection).toEqual({
      kind: 'favorites',
      label: 3,
    });
  });
  it('drops a label no favorites or kept list can take (#2581)', () => {
    expect(selectionFromParams(pm({ view: 'all', label: '3' }), ON).selection).toEqual({
      kind: 'all',
      unread: false,
    });
    expect(selectionFromParams(pm({ view: 'shared', label: '3' }), ON).selection).toEqual({
      kind: 'shared',
    });
    expect(selectionFromParams(pm({ view: 'kept', label: '0' }), ON).selection).toEqual({
      kind: 'kept',
    });
    expect(selectionFromParams(pm({ view: 'kept', label: 'work' }), ON).selection).toEqual({
      kind: 'kept',
    });
  });
  it('reads view=shared into the shared selection', () => {
    expect(selectionFromParams(pm({ view: 'shared' }), ON).selection).toEqual({
      kind: 'shared',
    });
  });
  it('reads for-you', () => {
    expect(selectionFromParams(pm({ view: 'for-you' }), ON).selection).toEqual({
      kind: 'for-you',
      unread: false,
    });
  });

  it('reads your-stream with the unread switch off', () => {
    expect(selectionFromParams(pm({ view: 'your-stream' }), ON).selection).toEqual({
      kind: 'your-stream',
      unread: false,
    });
  });

  it('rejects non-positive/garbage ids', () => {
    expect(selectionFromParams(pm({ subscription: '0' }), ON).selection.kind).toBe('all');
    expect(selectionFromParams(pm({ tag: 'x' }), ON).selection.kind).toBe('all');
  });
  it('reads a search selection from a q of 3+ characters', () => {
    expect(selectionFromParams(pm({ q: 'angular' }), ON).selection).toEqual({
      kind: 'search',
      unread: false,
      term: 'angular',
    });
  });
  it('lets q win over a tag present in the same URL', () => {
    expect(selectionFromParams(pm({ q: 'angular', tag: '3' }), ON).selection).toEqual({
      kind: 'search',
      unread: false,
      term: 'angular',
    });
  });
  it('ignores a q shorter than the minimum and falls back to all', () => {
    expect(selectionFromParams(pm({ q: 'an' }), ON).selection.kind).toBe('all');
  });
  it('ignores an empty or whitespace-only q', () => {
    expect(selectionFromParams(pm({ q: '' }), ON).selection.kind).toBe('all');
    expect(selectionFromParams(pm({ q: '   ' }), ON).selection.kind).toBe('all');
  });

  describe('trailing space as the whole-word signal (#408 follow-up)', () => {
    it('keeps a trailing space in the selection term', () => {
      expect(selectionFromParams(pm({ q: 'punk ' }), ON).selection).toEqual({
        kind: 'search',
        unread: false,
        term: 'punk ',
      });
    });
    it('strips leading whitespace and collapses inner runs, but keeps the one trailing space', () => {
      expect(selectionFromParams(pm({ q: '  angular   js  ' }), ON).selection).toEqual({
        kind: 'search',
        unread: false,
        term: 'angular js ',
      });
    });
    it('measures the minimum length on the trimmed value, so a trailing space does not buy an extra character', () => {
      // 'ab ' is 3 raw characters but 2 once the trailing space is set aside.
      expect(selectionFromParams(pm({ q: 'ab ' }), ON).selection.kind).toBe('all');
    });
  });
});

describe('listSelectionFrom (#579)', () => {
  it('reads the list a search is layered over', () => {
    expect(listSelectionFrom({ tag: '5', q: 'angular' }, ON)).toEqual({
      kind: 'tag',
      id: 5,
      unread: false,
    });
  });

  it('reads a plain list unchanged', () => {
    expect(listSelectionFrom({ view: 'favorites' }, ON)).toEqual({
      kind: 'favorites',
    });
  });

  it('does not touch the parameters it is given', () => {
    const params = { tag: '5', q: 'angular' };

    listSelectionFrom(params, ON);

    expect(params).toEqual({ tag: '5', q: 'angular' });
  });
});

describe('the muted layer over a list (#2649)', () => {
  it('reads muted=1 beside an unchanged selection, and asks for no URL change', () => {
    const parsed = selectionFromParams(pm({ tag: '3', muted: '1' }), ON);

    expect(parsed.muted).toBe(true);
    expect(parsed.selection).toEqual(selectionFromParams(pm({ tag: '3' }), ON).selection);
    expect(parsed.urlCorrection).toBeNull();
  });

  it('reads no muted layer without muted=1', () => {
    expect(selectionFromParams(pm({ tag: '3' }), ON).muted).toBe(false);
    expect(selectionFromParams(pm({ tag: '3', muted: '0' }), ON).muted).toBe(false);
  });

  it('keeps muted=1 through a Trending window correction, which names the window alone', () => {
    const parsed = selectionFromParams(pm({ view: 'trending', muted: '1' }), ON);

    expect(parsed.urlCorrection).toEqual({ window: 'day' });
  });

  it('reads muted=1 under a saved-search path too', () => {
    const parsed = selectionFromRoute(
      convertToParamMap({ savedSearch: '42-climate' }),
      convertToParamMap({ muted: '1' }),
      ON,
    );

    expect(parsed.muted).toBe(true);
  });

  it('reads the one term a Settings row narrows the layer to', () => {
    expect(selectionFromParams(pm({ view: 'all', muted: '1', mutedTerm: '7' }), ON).mutedTerm).toBe(
      7,
    );
    expect(selectionFromParams(pm({ view: 'all', muted: '1' }), ON).mutedTerm).toBeNull();
    expect(selectionFromParams(pm({ view: 'all', mutedTerm: 'x' }), ON).mutedTerm).toBeNull();
  });

  it('is cleared by every navigation that picks a list', () => {
    expect(selectionQueryParams({ tag: 3 }).muted).toBeNull();
    expect(selectionQueryParams({ tag: 3 }).mutedTerm).toBeNull();
  });
});

describe('selectionQueryParams', () => {
  it('pins the selection vocabulary — this must not shrink silently', () => {
    expect(Object.keys(selectionQueryParams({})).sort()).toEqual(
      [
        'entry',
        'feedKind',
        'group',
        'label',
        'link',
        'muted',
        'mutedTerm',
        'network',
        'q',
        'subscription',
        'tag',
        'view',
        'window',
      ].sort(),
    );
  });
  it('nulls every selection parameter the caller did not set', () => {
    expect(selectionQueryParams({})).toEqual({
      view: null,
      tag: null,
      network: null,
      feedKind: null,
      group: null,
      subscription: null,
      entry: null,
      link: null,
      muted: null,
      mutedTerm: null,
      q: null,
      window: null,
      label: null,
    });
  });
  it('keeps only the params the caller set, nulling the rest', () => {
    expect(selectionQueryParams({ tag: 3 })).toEqual({
      view: null,
      tag: 3,
      network: null,
      feedKind: null,
      group: null,
      subscription: null,
      entry: null,
      link: null,
      muted: null,
      mutedTerm: null,
      q: null,
      window: null,
      label: null,
    });
    expect(selectionQueryParams({ subscription: 7 })).toEqual({
      view: null,
      tag: null,
      network: null,
      feedKind: null,
      group: null,
      subscription: 7,
      entry: null,
      link: null,
      muted: null,
      mutedTerm: null,
      q: null,
      window: null,
      label: null,
    });
    expect(selectionQueryParams({ view: 'favorites' })).toEqual({
      view: 'favorites',
      tag: null,
      network: null,
      feedKind: null,
      group: null,
      subscription: null,
      entry: null,
      link: null,
      muted: null,
      mutedTerm: null,
      q: null,
      window: null,
      label: null,
    });
  });
  it('clears q along with everything else when nothing is set', () => {
    expect(selectionQueryParams({ q: null })).toEqual({
      view: null,
      tag: null,
      network: null,
      feedKind: null,
      group: null,
      subscription: null,
      entry: null,
      link: null,
      muted: null,
      mutedTerm: null,
      q: null,
      window: null,
      label: null,
    });
  });
  // The results are cached so that a [queryParams] binding — one per sidebar
  // feed, per tag, per row's source pills — stops allocating a new object on
  // every change-detection pass and making RouterLink rebuild its href.
  describe('the shared result objects (#408 cleanup)', () => {
    it('hands the same reference back for the same argument', () => {
      expect(selectionQueryParams({ tag: 3 })).toBe(selectionQueryParams({ tag: 3 }));
      expect(selectionQueryParams({})).toBe(selectionQueryParams({}));
    });

    it('keeps different arguments apart', () => {
      expect(selectionQueryParams({ tag: 3 })).not.toBe(selectionQueryParams({ tag: 4 }));
      expect(selectionQueryParams({ tag: 3 })).not.toBe(selectionQueryParams({ subscription: 3 }));
      expect(selectionQueryParams({ view: 'favorites' })).not.toBe(
        selectionQueryParams({ view: 'kept' }),
      );
    });

    it('does not cache a search term, whose values are unbounded', () => {
      // One entry per term the user ever types would grow without limit, and
      // that call site is a single navigation rather than a template binding.
      expect(selectionQueryParams({ q: 'punk' })).not.toBe(selectionQueryParams({ q: 'punk' }));
      expect(selectionQueryParams({ q: 'punk' })).toEqual(selectionQueryParams({ q: 'punk' }));
    });

    it('still nulls the whole vocabulary on a cache hit', () => {
      selectionQueryParams({ tag: 9 });

      expect(selectionQueryParams({ tag: 9 })).toEqual({
        view: null,
        tag: 9,
        network: null,
        feedKind: null,
        group: null,
        subscription: null,
        entry: null,
        link: null,
        muted: null,
        mutedTerm: null,
        q: null,
        window: null,
        label: null,
      });
    });
  });

  it('sets q and clears the rest for a search', () => {
    expect(selectionQueryParams({ q: 'angular' })).toEqual({
      view: null,
      tag: null,
      network: null,
      feedKind: null,
      group: null,
      subscription: null,
      entry: null,
      link: null,
      muted: null,
      mutedTerm: null,
      q: 'angular',
      window: null,
      label: null,
    });
  });
});

describe('selectionFromRoute', () => {
  const noQuery = convertToParamMap({});

  it('maps the "all" path segment to the combined saved-searches selection', () => {
    const { selection } = selectionFromRoute(
      convertToParamMap({ savedSearch: 'all' }),
      noQuery,
      ON,
    );
    expect(selection).toEqual({ kind: 'saved-searches', unread: false });
  });

  it('maps a slug to a single saved-search selection by its leading id', () => {
    const { selection } = selectionFromRoute(
      convertToParamMap({ savedSearch: '42-climate' }),
      noQuery,
      ON,
    );
    expect(selection).toEqual({ kind: 'saved-search', id: 42, unread: false });
  });

  it('falls back to the combined view for a slug with no leading id', () => {
    const { selection } = selectionFromRoute(
      convertToParamMap({ savedSearch: 'climate' }),
      noQuery,
      ON,
    );
    expect(selection).toEqual({ kind: 'saved-searches', unread: false });
  });

  it('falls back to the combined view for a slug whose leading digits are not anchored (#1118)', () => {
    // "42x" is not a valid leading id: entryIdFromParam's anchored regex
    // requires the digits to end the slug or be followed by a hyphen.
    const { selection } = selectionFromRoute(
      convertToParamMap({ savedSearch: '42x' }),
      noQuery,
      ON,
    );
    expect(selection).toEqual({ kind: 'saved-searches', unread: false });
  });

  it('ignores an unread parameter on a path selection (#1126)', () => {
    const { selection } = selectionFromRoute(
      convertToParamMap({ savedSearch: '42-climate' }),
      convertToParamMap({ unread: '1' }),
      ON,
    );
    expect(isUnreadOnly(selection)).toBe(false);
  });

  it('falls back to query-param selection when no saved-search segment is present', () => {
    const { selection } = selectionFromRoute(noQuery, convertToParamMap({ tag: '7' }), ON);
    expect(selection).toEqual({ kind: 'tag', id: 7, unread: false });
  });

  it('carries the entry overlay onto a single saved-search path', () => {
    const { entryId } = selectionFromRoute(
      convertToParamMap({ savedSearch: '42-climate' }),
      convertToParamMap({ entry: '99' }),
      ON,
    );
    expect(entryId).toBe(99);
  });

  it('carries the entry overlay onto the combined saved-search path', () => {
    const { entryId } = selectionFromRoute(
      convertToParamMap({ savedSearch: 'all' }),
      convertToParamMap({ entry: '99' }),
      ON,
    );
    expect(entryId).toBe(99);
  });
});
