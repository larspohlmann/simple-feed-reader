import { queryFromSelection } from './entry-query';

describe('queryFromSelection', () => {
  it('loads no entry list for notifications', () => {
    expect(queryFromSelection({ kind: 'notifications', network: 'lemmy' })).toBeNull();
  });

  it('maps all/tag/subscription through the unread toggle', () => {
    expect(queryFromSelection({ kind: 'all', unread: true })).toEqual({ view: 'unread' });
    expect(queryFromSelection({ kind: 'all', unread: false })).toEqual({ view: 'all' });
    expect(queryFromSelection({ kind: 'tag', id: 3, unread: true })).toEqual({
      view: 'unread',
      tag: 3,
    });
    expect(queryFromSelection({ kind: 'subscription', id: 7, unread: false })).toEqual({
      view: 'all',
      subscription: 7,
    });
  });
  it("maps a network's view through the unread toggle", () => {
    expect(queryFromSelection({ kind: 'network', unread: true, network: 'bluesky' })).toEqual({
      view: 'unread',
      network: 'bluesky',
    });
  });
  it('maps curated views directly', () => {
    expect(queryFromSelection({ kind: 'favorites' })).toEqual({
      view: 'favorites',
    });
    expect(queryFromSelection({ kind: 'kept' })).toEqual({ view: 'kept' });
  });
  it('asks for the labelled articles, whole or one label of them (#3215)', () => {
    expect(queryFromSelection({ kind: 'labeled', unread: false })).toEqual({ view: 'labeled' });
    expect(queryFromSelection({ kind: 'labeled', unread: false, label: 3 })).toEqual({
      view: 'labeled',
      label: 3,
    });
  });
  it('sends the unread switch beside the labelled view (#3228)', () => {
    expect(queryFromSelection({ kind: 'labeled', unread: true })).toEqual({
      view: 'labeled',
      unread: true,
    });
    expect(queryFromSelection({ kind: 'labeled', unread: true, label: 3 })).toEqual({
      view: 'labeled',
      unread: true,
      label: 3,
    });
  });
  it('narrows a favorites or kept list to its label (#2581)', () => {
    expect(queryFromSelection({ kind: 'favorites', label: 3 })).toEqual({
      view: 'favorites',
      label: 3,
    });
    expect(queryFromSelection({ kind: 'kept', label: 'unlabeled', order: 'oldest' })).toEqual({
      view: 'kept',
      label: 'unlabeled',
      order: 'oldest',
    });
    expect(queryFromSelection({ kind: 'shared' })).toEqual({
      view: 'shared',
    });
    expect(queryFromSelection({ kind: 'for-you', unread: false })).toEqual({
      view: 'for-you',
    });
  });
  // For you is the one list whose unread filter cannot be a view: the ranked
  // feed IS the view, so the filter rides beside it (#710).
  it('asks the ranked feed for unread picks with a flag, not a view', () => {
    expect(queryFromSelection({ kind: 'for-you', unread: true })).toEqual({
      view: 'for-you',
      unread: true,
    });
  });
  it('asks Your stream by its own view, the unread switch as a flag', () => {
    expect(queryFromSelection({ kind: 'your-stream', unread: false })).toEqual({
      view: 'your-stream',
    });
    expect(queryFromSelection({ kind: 'your-stream', unread: true })).toEqual({
      view: 'your-stream',
      unread: true,
    });
  });
  it('maps a search selection to view=all with q', () => {
    expect(queryFromSelection({ kind: 'search', unread: false, term: 'angular' })).toEqual({
      view: 'all',
      q: 'angular',
    });
  });
  it('passes a trailing space through unchanged — the server reads it as whole-word match', () => {
    expect(queryFromSelection({ kind: 'search', unread: false, term: 'punk ' })).toEqual({
      view: 'all',
      q: 'punk ',
    });
  });
  it('routes a single saved-search selection to its id', () => {
    expect(queryFromSelection({ kind: 'saved-search', id: 42, unread: false })).toEqual({
      view: 'all',
      savedSearchId: 42,
    });
  });
  it('carries unread on a single saved-search selection', () => {
    expect(queryFromSelection({ kind: 'saved-search', id: 42, unread: true })).toEqual({
      view: 'all',
      savedSearchId: 42,
      unread: true,
    });
  });
});
