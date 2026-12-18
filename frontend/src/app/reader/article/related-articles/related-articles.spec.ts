import { HttpErrorResponse } from '@angular/common/http';
import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { EMPTY, NEVER, Observable, Subject, of, throwError } from 'rxjs';
import { anEntry } from '../../../../testing/entry-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { ReaderApi } from '../../reader-api';
import { EntryRowCache } from '../../state/entry-row-cache';
import { StoryRef } from '../../trending/trending.models';
import { RelatedArticlesPage, RelatedTarget } from './related-articles.models';
import { RelatedArticles } from './related-articles';
import { RelatedArticlesApi } from './related-articles-api';
import { RelatedTrail } from './related-trail';

function aPage(ids: number[], nextCursor: string | null, memberCount = 3): RelatedArticlesPage {
  return { entries: ids.map((id) => anEntry({ id })), nextCursor, memberCount, story: null };
}

function inStory(page: RelatedArticlesPage, story: StoryRef): RelatedArticlesPage {
  return { ...page, story };
}

const STORY_12: StoryRef = { id: 12, followed: false };

const ENTRY_7: RelatedTarget = { kind: 'entry', id: 7 };
const ENTRY_8: RelatedTarget = { kind: 'entry', id: 8 };

describe('RelatedArticles', () => {
  const relatedArticles = jest.fn();
  const countAnswer = jest.fn<Observable<RelatedArticlesPage>, [RelatedTarget]>();
  const entryStates = jest.fn();
  const updateState = jest.fn();
  let pages: Observable<RelatedArticlesPage>[];
  let related: RelatedArticles;
  let trendingEnabled: WritableSignal<boolean>;
  const takeReturn = jest.fn<boolean, []>();

  const pageRequests = () =>
    relatedArticles.mock.calls.filter((call: unknown[]) => call[2] === undefined);

  beforeEach(() => {
    pages = [];
    countAnswer.mockReset().mockReturnValue(of(aPage([], null)));
    relatedArticles
      .mockReset()
      .mockImplementation((target: RelatedTarget, _cursor: string | null, limit?: number) =>
        limit === 1 ? countAnswer(target) : (pages.shift() ?? EMPTY),
      );
    entryStates.mockReset().mockReturnValue(of([]));
    updateState.mockReset();
    trendingEnabled = signal(true);
    takeReturn.mockReset().mockReturnValue(false);
    TestBed.configureTestingModule({
      providers: [
        RelatedArticles,
        { provide: RelatedArticlesApi, useValue: { page: relatedArticles } },
        { provide: ReaderApi, useValue: { entryStates, updateState } },
        { provide: PreferencesService, useValue: { trendingEnabled } },
        { provide: RelatedTrail, useValue: { takeReturn } },
        provideConnectivityForTest(),
      ],
    });
    related = TestBed.inject(RelatedArticles);
  });

  it('reveals itself on the article back stepped to, as the reader left it there (#2965)', () => {
    takeReturn.mockReturnValue(true);
    const revealed = jest.fn();
    related.revealed.subscribe(revealed);
    pages.push(of(aPage([1, 2], null)));

    related.show(ENTRY_7);

    expect(related.expanded()).toBe(true);
    expect(related.items().map((item) => item.id)).toEqual([1, 2]);
    expect(revealed).toHaveBeenCalledTimes(1);
    expect(countAnswer).not.toHaveBeenCalled();
  });

  it('takes no return for a page with nothing to list', () => {
    takeReturn.mockReturnValue(true);

    related.show(null);

    expect(takeReturn).not.toHaveBeenCalled();
  });

  it('names the story from the count, before the section opens', () => {
    countAnswer.mockReturnValue(of(inStory(aPage([], null), STORY_12)));

    related.show(ENTRY_7);

    expect(related.story()).toEqual(STORY_12);
    expect(related.expanded()).toBe(false);
  });

  it('takes the story from the page when it opens without a count', () => {
    takeReturn.mockReturnValue(true);
    pages.push(of(inStory(aPage([1], null), STORY_12)));

    related.show(ENTRY_7);

    expect(related.story()).toEqual(STORY_12);
  });

  it('forgets the story when the target changes', () => {
    countAnswer
      .mockReturnValueOnce(of(inStory(aPage([], null), STORY_12)))
      .mockReturnValueOnce(NEVER);
    related.show(ENTRY_7);

    related.show(ENTRY_8);

    expect(related.story()).toBeNull();
  });

  it('never gives the old story to the new article when its answer comes late', () => {
    const first = new Subject<RelatedArticlesPage>();
    countAnswer.mockReturnValueOnce(first).mockReturnValueOnce(NEVER);
    related.show(ENTRY_7);
    related.show(ENTRY_8);

    first.next(inStory(aPage([], null), STORY_12));

    expect(related.story()).toBeNull();
  });

  describe('whether its answer is pending', () => {
    it('is while the count is out', () => {
      const count = new Subject<RelatedArticlesPage>();
      countAnswer.mockReturnValue(count);

      related.show(ENTRY_7);
      expect(related.answerPending()).toBe(true);

      count.next(aPage([], null, 0));
      expect(related.answerPending()).toBe(false);
    });

    it('is not once the count fails', () => {
      countAnswer.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 500 })));

      related.show(ENTRY_7);

      expect(related.answerPending()).toBe(false);
    });

    it('is while the first page of a revealed section is out', () => {
      takeReturn.mockReturnValue(true);
      pages.push(NEVER);

      related.show(ENTRY_7);

      expect(related.answerPending()).toBe(true);
    });

    it('is not for a null target', () => {
      related.show(null);

      expect(related.answerPending()).toBe(false);
    });

    it('is not for the next target once its count is answered', () => {
      const first = new Subject<RelatedArticlesPage>();
      countAnswer.mockReturnValueOnce(first);
      related.show(ENTRY_7);

      related.show(ENTRY_8);

      expect(related.answerPending()).toBe(false);
    });
  });

  it('only counts while collapsed', () => {
    related.show(ENTRY_7);

    expect(relatedArticles).toHaveBeenCalledTimes(1);
    expect(relatedArticles).toHaveBeenCalledWith(ENTRY_7, null, 1);
    expect(related.memberCount()).toBe(3);
    expect(related.shown()).toBe(true);
    expect(related.expanded()).toBe(false);
    expect(related.items()).toEqual([]);
    expect(related.hasMore()).toBe(false);
    expect(entryStates).not.toHaveBeenCalled();
  });

  it('lists the first page when it first opens', () => {
    pages.push(of(aPage([1, 2], 'next')));
    related.show(ENTRY_7);

    related.expand();

    expect(relatedArticles).toHaveBeenLastCalledWith(ENTRY_7, null);
    expect(related.items().map((entry) => entry.id)).toEqual([1, 2]);
    expect(related.memberCount()).toBe(3);
    expect(related.expanded()).toBe(true);
    expect(related.hasMore()).toBe(true);
  });

  it('lists the first page once, however often it opens', () => {
    pages.push(of(aPage([1], null)));
    related.show(ENTRY_7);

    related.toggle();
    related.toggle();
    related.toggle();
    related.expand();

    expect(pageRequests()).toHaveLength(1);
    expect(related.items().map((entry) => entry.id)).toEqual([1]);
  });

  it('appends the next page on loadMore', () => {
    pages.push(of(aPage([1, 2], 'next')), of(aPage([3], null)));
    related.show(ENTRY_7);
    related.expand();

    related.loadMore();

    expect(relatedArticles).toHaveBeenLastCalledWith(ENTRY_7, 'next');
    expect(related.items().map((entry) => entry.id)).toEqual([1, 2, 3]);
    expect(related.hasMore()).toBe(false);
    expect(related.loadingMore()).toBe(false);
  });

  it('ignores loadMore without a further page', () => {
    pages.push(of(aPage([1], null, 1)));
    related.show(ENTRY_7);
    related.expand();

    related.loadMore();

    expect(pageRequests()).toHaveLength(1);
  });

  it('collapses and clears when the target changes', () => {
    pages.push(of(aPage([1], null)));
    countAnswer.mockReturnValueOnce(of(aPage([], null))).mockReturnValueOnce(NEVER);
    related.show(ENTRY_7);
    related.expand();
    expect(related.expanded()).toBe(true);

    related.show(ENTRY_8);

    expect(related.expanded()).toBe(false);
    expect(related.items()).toEqual([]);
    expect(related.shown()).toBe(false);
  });

  it('toggles expanded', () => {
    related.show(ENTRY_7);

    related.toggle();
    expect(related.expanded()).toBe(true);
    related.toggle();
    expect(related.expanded()).toBe(false);
  });

  it('ignores a count for an article that is no longer open', () => {
    const first = new Subject<RelatedArticlesPage>();
    countAnswer.mockReturnValueOnce(first).mockReturnValueOnce(of(aPage([], null, 1)));
    related.show(ENTRY_7);
    related.show(ENTRY_8);

    first.next(aPage([], null, 5));

    expect(related.memberCount()).toBe(1);
  });

  it('ignores a page for an article that is no longer open', () => {
    const first = new Subject<RelatedArticlesPage>();
    pages.push(first);
    related.show(ENTRY_7);
    related.expand();
    related.show(ENTRY_8);

    first.next(aPage([1, 2], null));

    expect(related.items()).toEqual([]);
  });

  it('shows nothing after an error', () => {
    countAnswer.mockReturnValue(throwError(() => new Error('boom')));

    expect(() => related.show(ENTRY_7)).not.toThrow();

    expect(related.shown()).toBe(false);
    expect(related.items()).toEqual([]);
  });

  it('shows nothing for a null target', () => {
    related.show(null);
    related.expand();

    expect(relatedArticles).not.toHaveBeenCalled();
    expect(related.shown()).toBe(false);
  });

  it("asks for the cards' own state, as a list does", () => {
    pages.push(of(aPage([1, 2], null)));
    related.show(ENTRY_7);

    related.expand();

    expect(entryStates).toHaveBeenCalledWith([1, 2]);
  });

  it("flips a card's star while the shell saves it and puts it back when the save fails", () => {
    pages.push(of(aPage([1], null, 1)));
    const save = new Subject<never>();
    updateState.mockReturnValue(save);
    const onFailed = jest.fn();
    related.show(ENTRY_7);
    related.expand();

    TestBed.inject(EntryRowCache).saveState(1, { isFavorite: true }, { onFailed });
    expect(related.items()[0].isFavorite).toBe(true);

    save.error(new HttpErrorResponse({ status: 500 }));
    expect(related.items()[0].isFavorite).toBe(false);
    expect(onFailed).toHaveBeenCalled();
  });

  it('lets go of the cards of the article it no longer shows', () => {
    pages.push(of(aPage([1], null, 1)));
    related.show(ENTRY_7);
    related.expand();

    related.show(ENTRY_8);

    expect(TestBed.inject(EntryRowCache).entry(1)).toBeNull();
  });

  it('keeps what it shows when the same target is shown again', () => {
    pages.push(of(aPage([1], null)));
    related.show({ kind: 'link', url: 'https://x.test/a' });
    related.expand();

    related.show({ kind: 'link', url: 'https://x.test/a' });

    expect(relatedArticles).toHaveBeenCalledTimes(2);
    expect(related.expanded()).toBe(true);
    expect(related.items().map((entry) => entry.id)).toEqual([1]);
  });

  it('asks for nothing while Trending is off', () => {
    trendingEnabled.set(false);

    related.show(ENTRY_7);

    expect(relatedArticles).not.toHaveBeenCalled();
    expect(related.shown()).toBe(false);
  });

  it('follows Trending being switched on and off', () => {
    trendingEnabled.set(false);
    related.show(ENTRY_7);

    trendingEnabled.set(true);
    TestBed.tick();
    expect(relatedArticles).toHaveBeenCalledWith(ENTRY_7, null, 1);
    expect(related.shown()).toBe(true);

    trendingEnabled.set(false);
    TestBed.tick();
    expect(related.shown()).toBe(false);
  });

  it('asks to be scrolled to at once, while its first page still loads', () => {
    const first = new Subject<RelatedArticlesPage>();
    countAnswer.mockReturnValue(of(aPage([1], null)));
    pages.push(first);
    related.show(ENTRY_7);
    const reveals = jest.fn();
    related.revealed.subscribe(reveals);

    related.reveal();
    expect([related.expanded(), related.loadingFirstPage()]).toEqual([true, true]);
    expect(reveals).toHaveBeenCalledTimes(1);

    first.next(aPage([1], null));
    expect(related.loadingFirstPage()).toBe(false);
    expect(reveals).toHaveBeenCalledTimes(1);
  });

  it('waits for its first page to be scrolled to while it shows nothing yet (#2965)', () => {
    const first = new Subject<RelatedArticlesPage>();
    takeReturn.mockReturnValue(true);
    pages.push(first);
    const reveals = jest.fn();
    related.revealed.subscribe(reveals);

    related.show(ENTRY_7);
    expect(reveals).not.toHaveBeenCalled();

    first.next(aPage([1], null));
    expect(reveals).toHaveBeenCalledTimes(1);
  });

  it('asks to be scrolled to at once when its first page is already there', () => {
    pages.push(of(aPage([1], null)));
    related.show(ENTRY_7);
    related.toggle();
    related.toggle();
    const reveals = jest.fn();
    related.revealed.subscribe(reveals);

    related.reveal();

    expect(reveals).toHaveBeenCalledTimes(1);
    expect(pageRequests()).toHaveLength(1);
  });

  it('asks to be scrolled to even when its first page fails', () => {
    pages.push(throwError(() => new Error('boom')));
    related.show(ENTRY_7);
    const reveals = jest.fn();
    related.revealed.subscribe(reveals);

    related.reveal();

    expect(reveals).toHaveBeenCalledTimes(1);
  });

  it('drops a pending scroll when another article opens', () => {
    pages.push(NEVER, of(aPage([2], null)));
    countAnswer.mockReturnValue(NEVER);
    related.show(ENTRY_7);
    const reveals = jest.fn();
    related.revealed.subscribe(reveals);
    related.reveal();

    related.show(ENTRY_8);
    related.expand();

    expect(reveals).not.toHaveBeenCalled();
  });
});
