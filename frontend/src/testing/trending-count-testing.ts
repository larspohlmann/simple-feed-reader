import { Provider, signal } from '@angular/core';
import { TrendingCountStore } from '../app/reader/trending/trending-count.store';

type TrendingCountStub = Pick<TrendingCountStore, 'stories' | 'load' | 'reloadIfStale'>;

/** A badge store that asks nothing; its `load` and `reloadIfStale` are spies a spec can assert on. */
export function stubTrendingCount(): TrendingCountStub {
  return { stories: signal(0), load: jest.fn(), reloadIfStale: jest.fn() };
}

export function provideTrendingCountStub(stub: TrendingCountStub = stubTrendingCount()): Provider {
  return { provide: TrendingCountStore, useValue: stub };
}
