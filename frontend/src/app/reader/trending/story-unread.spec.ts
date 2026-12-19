import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Selection } from '../query/query';
import { ReaderRouteState } from '../shell/reader-route-state.service';
import { TrendingBuiltAt } from './trending-built-at';
import { TrendingUnreadStore } from './trending-unread.store';
import { STORY_UNREAD, provideStoryUnread } from './story-unread';

describe('provideStoryUnread (#3104)', () => {
  const selection = signal<Selection>({ kind: 'trending', window: 'day' } as Selection);
  const load = jest.fn();

  beforeEach(() => {
    load.mockClear();
    selection.set({ kind: 'trending', window: 'day' } as Selection);
    TestBed.configureTestingModule({
      providers: [
        provideStoryUnread(),
        { provide: ReaderRouteState, useValue: { selection } },
        { provide: TrendingUnreadStore, useValue: { load, countUnread: () => 0 } },
      ],
    });
    TestBed.inject(STORY_UNREAD);
    TestBed.tick();
  });

  it('loads the counts for the Trending window on screen', () => {
    expect(load).toHaveBeenCalledWith('day');
  });

  it('loads them again when the reader switches window', () => {
    selection.set({ kind: 'trending', window: 'week' } as Selection);
    TestBed.tick();

    expect(load).toHaveBeenLastCalledWith('week');
  });

  it('loads them again once the window on screen is rebuilt', () => {
    load.mockClear();
    TestBed.inject(TrendingBuiltAt).record('day', '2026-12-19T12:00:00+00:00');
    TestBed.tick();

    expect(load).toHaveBeenCalledWith('day');
  });

  it('asks nothing while the list on screen is not Trending', () => {
    load.mockClear();
    selection.set({ kind: 'all', unread: false } as Selection);
    TestBed.tick();

    expect(load).not.toHaveBeenCalled();
  });
});
