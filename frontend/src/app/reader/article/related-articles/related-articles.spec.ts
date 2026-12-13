import { HttpErrorResponse } from '@angular/common/http';
import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { anEntry } from '../../../../testing/entry-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { ReaderApi } from '../../reader-api';
import { EntryRowCache } from '../../state/entry-row-cache';
import { RelatedArticlesPage } from './related-articles.models';
import { RelatedArticles } from './related-articles';

function aPage(ids: number[], nextCursor: string | null, memberCount = 3): RelatedArticlesPage {
  return { entries: ids.map((id) => anEntry({ id })), nextCursor, memberCount };
}

describe('RelatedArticles', () => {
  const relatedArticles = jest.fn();
  const entryStates = jest.fn();
  const updateState = jest.fn();
  let related: RelatedArticles;
  let trendingEnabled: WritableSignal<boolean>;

  beforeEach(() => {
    relatedArticles.mockReset();
    entryStates.mockReset().mockReturnValue(of([]));
    updateState.mockReset();
    trendingEnabled = signal(true);
    TestBed.configureTestingModule({
      providers: [
        RelatedArticles,
        { provide: ReaderApi, useValue: { relatedArticles, entryStates, updateState } },
        { provide: PreferencesService, useValue: { trendingEnabled } },
        provideConnectivityForTest(),
      ],
    });
    related = TestBed.inject(RelatedArticles);
  });

  it('lists the first page and its count', () => {
    relatedArticles.mockReturnValue(of(aPage([1, 2], 'next')));

    related.show({ kind: 'entry', id: 7 });

    expect(relatedArticles).toHaveBeenCalledWith({ kind: 'entry', id: 7 }, null);
    expect(related.items().map((entry) => entry.id)).toEqual([1, 2]);
    expect(related.memberCount()).toBe(3);
    expect(related.shown()).toBe(true);
    expect(related.expanded()).toBe(false);
    expect(related.hasMore()).toBe(true);
  });

  it('appends the next page on loadMore', () => {
    relatedArticles
      .mockReturnValueOnce(of(aPage([1, 2], 'next')))
      .mockReturnValueOnce(of(aPage([3], null)));
    related.show({ kind: 'entry', id: 7 });

    related.loadMore();

    expect(relatedArticles).toHaveBeenLastCalledWith({ kind: 'entry', id: 7 }, 'next');
    expect(related.items().map((entry) => entry.id)).toEqual([1, 2, 3]);
    expect(related.hasMore()).toBe(false);
    expect(related.loadingMore()).toBe(false);
  });

  it('ignores loadMore without a further page', () => {
    relatedArticles.mockReturnValue(of(aPage([1], null, 1)));
    related.show({ kind: 'entry', id: 7 });

    related.loadMore();

    expect(relatedArticles).toHaveBeenCalledTimes(1);
  });

  it('collapses and clears when the target changes', () => {
    const second = new Subject<RelatedArticlesPage>();
    relatedArticles.mockReturnValueOnce(of(aPage([1], null))).mockReturnValueOnce(second);
    related.show({ kind: 'entry', id: 7 });
    related.expand();
    expect(related.expanded()).toBe(true);

    related.show({ kind: 'entry', id: 8 });

    expect(related.expanded()).toBe(false);
    expect(related.items()).toEqual([]);
    expect(related.shown()).toBe(false);
  });

  it('toggles expanded', () => {
    relatedArticles.mockReturnValue(of(aPage([1], null)));
    related.show({ kind: 'entry', id: 7 });

    related.toggle();
    expect(related.expanded()).toBe(true);
    related.toggle();
    expect(related.expanded()).toBe(false);
  });

  it('ignores a response for an article that is no longer open', () => {
    const first = new Subject<RelatedArticlesPage>();
    relatedArticles.mockReturnValueOnce(first).mockReturnValueOnce(of(aPage([9], null, 1)));
    related.show({ kind: 'entry', id: 7 });
    related.show({ kind: 'entry', id: 8 });

    first.next(aPage([1, 2], null));

    expect(related.items().map((entry) => entry.id)).toEqual([9]);
  });

  it('shows nothing after an error', () => {
    relatedArticles.mockReturnValue(throwError(() => new Error('boom')));

    expect(() => related.show({ kind: 'entry', id: 7 })).not.toThrow();

    expect(related.shown()).toBe(false);
    expect(related.items()).toEqual([]);
  });

  it('shows nothing for a null target', () => {
    related.show(null);

    expect(relatedArticles).not.toHaveBeenCalled();
    expect(related.shown()).toBe(false);
  });

  it("asks for the cards' own state, as a list does", () => {
    relatedArticles.mockReturnValue(of(aPage([1, 2], null)));

    related.show({ kind: 'entry', id: 7 });

    expect(entryStates).toHaveBeenCalledWith([1, 2]);
  });

  it("flips a card's star while the shell saves it and puts it back when the save fails", () => {
    relatedArticles.mockReturnValue(of(aPage([1], null, 1)));
    const save = new Subject<never>();
    updateState.mockReturnValue(save);
    const onFailed = jest.fn();
    related.show({ kind: 'entry', id: 7 });

    TestBed.inject(EntryRowCache).saveState(1, { isFavorite: true }, { onFailed });
    expect(related.items()[0].isFavorite).toBe(true);

    save.error(new HttpErrorResponse({ status: 500 }));
    expect(related.items()[0].isFavorite).toBe(false);
    expect(onFailed).toHaveBeenCalled();
  });

  it('lets go of the cards of the article it no longer shows', () => {
    relatedArticles
      .mockReturnValueOnce(of(aPage([1], null, 1)))
      .mockReturnValueOnce(of(aPage([], null, 0)));
    related.show({ kind: 'entry', id: 7 });

    related.show({ kind: 'entry', id: 8 });

    expect(TestBed.inject(EntryRowCache).entry(1)).toBeNull();
  });

  it('keeps what it shows when the same target is shown again', () => {
    relatedArticles.mockReturnValue(of(aPage([1], null)));
    related.show({ kind: 'link', url: 'https://x.test/a' });
    related.expand();

    related.show({ kind: 'link', url: 'https://x.test/a' });

    expect(relatedArticles).toHaveBeenCalledTimes(1);
    expect(related.expanded()).toBe(true);
    expect(related.items().map((entry) => entry.id)).toEqual([1]);
  });

  it('asks for nothing while Trending is off', () => {
    trendingEnabled.set(false);

    related.show({ kind: 'entry', id: 7 });

    expect(relatedArticles).not.toHaveBeenCalled();
    expect(related.shown()).toBe(false);
  });

  it('follows Trending being switched on and off', () => {
    relatedArticles.mockReturnValue(of(aPage([1], null)));
    trendingEnabled.set(false);
    related.show({ kind: 'entry', id: 7 });

    trendingEnabled.set(true);
    TestBed.tick();
    expect(relatedArticles).toHaveBeenCalledWith({ kind: 'entry', id: 7 }, null);
    expect(related.shown()).toBe(true);

    trendingEnabled.set(false);
    TestBed.tick();
    expect(related.shown()).toBe(false);
  });

  it('reveals itself expanded', () => {
    const reveals = jest.fn();
    related.revealed.subscribe(reveals);

    related.reveal();

    expect(related.expanded()).toBe(true);
    expect(reveals).toHaveBeenCalledTimes(1);
  });
});
