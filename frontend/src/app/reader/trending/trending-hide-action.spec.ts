import { inject, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { aStory, aStoryArticle } from '../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { TestListContext } from '../../../testing/list-context-testing';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';
import { EntriesStore } from '../state/entries.store';
import { ListContext } from '../state/list-context';
import { ListItem } from '../state/list-item';
import { UNDO_OFFER_MS } from '../state/undo-offers';
import { TrendingHideAction } from './trending-hide-action';

describe('TrendingHideAction (#2017)', () => {
  let ctrl: HttpTestingController;
  let entries: EntriesStore;
  let list: ListContext;
  let action: TrendingHideAction;
  let badge = stubTrendingCount();
  const items = signal<ListItem[]>([]);

  const story = aStory({ id: 4, articles: [aStoryArticle({ id: 7 }), aStoryArticle({ id: 8 })] });
  const noContent = { status: 204, statusText: 'No Content' };
  const failed = { status: 500, statusText: 'err' };
  const problem = { type: 'x', title: 't', status: 500 };
  const hideRequest = () => ctrl.expectOne('https://api.test/api/trending/hidden');
  const undoRequest = () => ctrl.expectOne('https://api.test/api/trending/hidden/4');
  const offer = () => list.undoOffers.byId().get(7);
  const leaves = () => list.leavingIds().has(7);

  beforeEach(() => {
    jest.useFakeTimers();
    items.set([story]);
    badge = stubTrendingCount();
    TestBed.configureTestingModule({
      providers: [
        TrendingHideAction,
        provideHttpClient(),
        provideHttpClientTesting(),
        provideAccountIdentity(),
        provideTrendingCountStub(badge),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        {
          provide: ListContext,
          useFactory: () => new TestListContext(Object.assign(inject(EntriesStore), { items })),
        },
      ],
    });
    ctrl = TestBed.inject(HttpTestingController);
    entries = TestBed.inject(EntriesStore);
    list = TestBed.inject(ListContext);
    action = TestBed.inject(TrendingHideAction);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('hides the story and recounts the Trending badge once the server took it', () => {
    action.run(story);

    const { request } = hideRequestSent();
    expect([request.method, request.body]).toEqual(['POST', { storyId: 4 }]);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  it('lets the card leave at once and keeps it when the hide fails, and hides again on retry (#2066)', () => {
    action.run({ id: story.id, followed: false });
    expect(leaves()).toBe(true);

    hideRequest().flush(problem, failed);
    expect(leaves()).toBe(false);
    expect(offer()).toBeUndefined();
    expect(entries.error()).not.toBeNull();

    entries.retry();
    expect(leaves()).toBe(true);
    hideRequest().flush(null, noContent);
    expect(entries.error()).toBeNull();
  });

  it("hides a story whose card the list does not hold, from the story's page (#2442)", () => {
    items.set([]);
    action.run({ id: 4, followed: true });

    hideRequestSent();
    expect(list.leavingIds().size).toBe(0);
    expect(list.undoOffers.byId().size).toBe(0);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  describe('undo (#3192)', () => {
    const hideThenUndo = (): void => {
      action.run(story);
      hideRequestSent();
      offer()!.undo();
    };

    it('stands an offer in for the card at once, until its time is up', () => {
      action.run(story);
      expect(offer()?.expired).toBe(false);
      hideRequestSent();

      jest.advanceTimersByTime(UNDO_OFFER_MS);
      expect(offer()?.expired).toBe(true);
      expect(leaves()).toBe(true);
    });

    it('puts the card back at once and recounts the badge once the server took it', () => {
      hideThenUndo();
      expect(offer()).toBeUndefined();
      expect(leaves()).toBe(false);
      expect(badge.load).toHaveBeenCalledTimes(1);

      const request = undoRequest();
      expect(request.request.method).toBe('DELETE');
      request.flush(null, noContent);
      expect(badge.load).toHaveBeenCalledTimes(2);
    });

    it('undone before the hide is saved, shows the card at once and asks the server after the hide', () => {
      action.run(story);
      offer()!.undo();
      expect(leaves()).toBe(false);
      expect(offer()).toBeUndefined();
      ctrl.expectNone('https://api.test/api/trending/hidden/4');

      hideRequestSent();
      undoRequest().flush(null, noContent);
      expect(leaves()).toBe(false);
      expect(badge.load).toHaveBeenCalledTimes(1);
    });

    it('undone before the hide fails, keeps the card and sends no undo', () => {
      action.run(story);
      offer()!.undo();
      hideRequest().flush(problem, failed);

      expect(leaves()).toBe(false);
      ctrl.expectNone('https://api.test/api/trending/hidden/4');
    });

    it('a hide tried again after an early undo stays hidden', () => {
      action.run(story);
      offer()!.undo();
      hideRequest().flush(problem, failed);

      entries.retry();
      hideRequestSent();
      expect(leaves()).toBe(true);
      ctrl.expectNone('https://api.test/api/trending/hidden/4');
    });

    it('takes the card away again when the undo fails, and undoes on retry', () => {
      hideThenUndo();
      undoRequest().flush(problem, failed);
      expect(leaves()).toBe(true);
      expect(entries.error()).not.toBeNull();

      entries.retry();
      expect(leaves()).toBe(false);
      undoRequest().flush(null, noContent);
      expect(entries.error()).toBeNull();
    });
  });

  function hideRequestSent() {
    const sent = hideRequest();
    sent.flush(null, noContent);
    return sent;
  }
});
