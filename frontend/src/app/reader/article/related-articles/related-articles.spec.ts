import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { anEntry } from '../../../../testing/entry-testing';
import { ReaderApi } from '../../reader-api';
import { RelatedArticlesPage } from './related-articles.models';
import { RelatedArticles } from './related-articles';

function aPage(ids: number[], nextCursor: string | null, memberCount = 3): RelatedArticlesPage {
  return { entries: ids.map((id) => anEntry({ id })), nextCursor, memberCount };
}

describe('RelatedArticles', () => {
  const relatedArticles = jest.fn();
  let related: RelatedArticles;

  beforeEach(() => {
    relatedArticles.mockReset();
    TestBed.configureTestingModule({
      providers: [RelatedArticles, { provide: ReaderApi, useValue: { relatedArticles } }],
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
});
