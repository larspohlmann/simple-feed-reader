import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { aStory, aStoryArticle } from '../../../testing/entry-testing';
import { StoryRef } from './trending.models';
import { StateSaveOutcome } from '../state/entries.store';
import { ListContext } from '../state/list-context';
import { ListItem } from '../state/list-item';
import { provideRouteListForTest } from '../../../testing/list-context-testing';
import { TrendingHideAction } from './trending-hide-action';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';

describe('TrendingHideAction (#2017)', () => {
  const hideTrendingStory = jest.fn<void, [StoryRef, StateSaveOutcome?]>();
  const unhideTrendingStory = jest.fn<void, [StoryRef, StateSaveOutcome?]>();
  const items = signal<ListItem[]>([]);
  let badge = stubTrendingCount();

  const action = (): TrendingHideAction => {
    TestBed.configureTestingModule({
      providers: [
        TrendingHideAction,
        ...provideRouteListForTest({ hideTrendingStory, unhideTrendingStory, items }),
        provideTrendingCountStub(badge),
      ],
    });
    return TestBed.inject(TrendingHideAction);
  };

  const story = aStory({ id: 4, articles: [aStoryArticle({ id: 7 }), aStoryArticle({ id: 8 })] });

  beforeEach(() => {
    items.set([story]);
    hideTrendingStory.mockReset();
    unhideTrendingStory.mockReset();
    badge = stubTrendingCount();
  });

  it('hides the story and recounts the Trending badge once the server took it', () => {
    action().run(story);

    expect(hideTrendingStory).toHaveBeenCalledWith(story, expect.any(Object));
    expect(badge.load).not.toHaveBeenCalled();
    hideTrendingStory.mock.calls[0][1]?.onSaved?.();
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  it('lets the card leave as each attempt starts and keeps it when the hide fails (#2066)', () => {
    action().run({ id: story.id, followed: false });
    const outcome = hideTrendingStory.mock.calls[0][1];

    const list = TestBed.inject(ListContext);
    outcome?.onStarted?.();
    expect(list.leavingIds().has(7)).toBe(true);
    outcome?.onFailed?.({ title: 'Nope', status: 500, type: 'about:blank' });
    expect(list.leavingIds().has(7)).toBe(false);
  });

  describe('undo (#3192)', () => {
    const problem = { title: 'Nope', status: 500, type: 'about:blank' };
    const list = () => TestBed.inject(ListContext);
    const offer = () => list().undoOffers.byId().get(7);
    const hideOutcome = () => hideTrendingStory.mock.calls[0][1]!;
    const undoOutcome = () => unhideTrendingStory.mock.calls[0][1]!;

    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    const hideThenUndo = (): void => {
      action().run(story);
      hideOutcome().onStarted?.();
      hideOutcome().onSaved?.();
      offer()!.undo!();
    };

    it('stands an offer in for the card, usable once the hide is saved', () => {
      action().run(story);

      hideOutcome().onStarted?.();
      expect(offer()).toEqual({ undo: null, expired: false });
      hideOutcome().onSaved?.();
      expect(offer()?.undo).toEqual(expect.any(Function));
    });

    it('withdraws the offer when the hide fails', () => {
      action().run(story);
      hideOutcome().onStarted?.();
      hideOutcome().onFailed?.(problem);

      expect(offer()).toBeUndefined();
    });

    it('puts the card back at once and recounts the badge once the server took it', () => {
      hideThenUndo();
      expect(unhideTrendingStory).toHaveBeenCalledWith(story, expect.any(Object));

      undoOutcome().onStarted?.();
      expect(offer()).toBeUndefined();
      expect(list().leavingIds().has(7)).toBe(false);
      expect(badge.load).toHaveBeenCalledTimes(1);
      undoOutcome().onSaved?.();
      expect(badge.load).toHaveBeenCalledTimes(2);
    });

    it('takes the card away again when the undo fails', () => {
      hideThenUndo();
      undoOutcome().onStarted?.();
      undoOutcome().onFailed?.(problem);

      expect(list().leavingIds().has(7)).toBe(true);
    });
  });

  it("hides a story whose card the list does not hold, from the story's page (#2442)", () => {
    items.set([]);
    action().run({ id: 4, followed: true });
    const outcome = hideTrendingStory.mock.calls[0][1];

    outcome?.onStarted?.();
    outcome?.onSaved?.();
    expect(TestBed.inject(ListContext).leavingIds().size).toBe(0);
    expect(TestBed.inject(ListContext).undoOffers.byId().size).toBe(0);
    expect(badge.load).toHaveBeenCalledTimes(1);
    expect(hideTrendingStory).toHaveBeenCalledWith({ id: 4, followed: true }, expect.any(Object));
  });
});
