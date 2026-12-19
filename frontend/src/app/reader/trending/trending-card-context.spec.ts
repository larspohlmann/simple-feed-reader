import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Selection } from '../query/query';
import { ReaderRouteState } from '../shell/reader-route-state.service';
import { TrendingBuiltAt } from './trending-built-at';
import { TrendingUnreadStore } from './trending-unread.store';
import { TRENDING_CARD_CONTEXT, provideTrendingCardContext } from './trending-card-context';

describe('provideTrendingCardContext (#3104)', () => {
  const selection = signal<Selection>({ kind: 'trending', window: 'day' } as Selection);
  const load = jest.fn();
  const leave = jest.fn();

  const context = () => TestBed.inject(TRENDING_CARD_CONTEXT);

  beforeEach(() => {
    load.mockClear();
    leave.mockClear();
    selection.set({ kind: 'trending', window: 'day' } as Selection);
    TestBed.configureTestingModule({
      providers: [
        provideTrendingCardContext(),
        { provide: ReaderRouteState, useValue: { selection } },
        { provide: TrendingUnreadStore, useValue: { load, leave, countUnread: () => 0 } },
      ],
    });
    context();
    TestBed.tick();
  });

  it('names the window of the Trending list on screen, and loads its counts', () => {
    expect(context().window()).toBe('day');
    expect(load).toHaveBeenCalledWith('day');
  });

  it('loads the counts again when the reader switches window', () => {
    selection.set({ kind: 'trending', window: 'week' } as Selection);
    TestBed.tick();

    expect(load).toHaveBeenLastCalledWith('week');
  });

  it('loads them again once the window on screen is rebuilt, and not for the same build twice', () => {
    load.mockClear();
    TestBed.inject(TrendingBuiltAt).record('day', '2026-12-19T12:00:00+00:00');
    TestBed.tick();
    TestBed.inject(TrendingBuiltAt).record('day', '2026-12-19T12:00:00+00:00');
    TestBed.tick();

    expect(load).toHaveBeenCalledTimes(1);
  });

  it('names no window, and leaves the counts, off the Trending list', () => {
    load.mockClear();
    selection.set({ kind: 'trending-story', id: 4 } as unknown as Selection);
    TestBed.tick();

    expect(context().window()).toBeNull();
    expect(leave).toHaveBeenCalled();
    expect(load).not.toHaveBeenCalled();
  });
});
