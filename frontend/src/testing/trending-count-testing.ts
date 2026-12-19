import { Provider, signal } from '@angular/core';
import { TrendingCountStore } from '../app/reader/trending/trending-count.store';

/** A badge store that asks nothing; its `load` and `reloadIfStale` are spies a spec can assert on. */
export function stubTrendingCount(): Pick<
  TrendingCountStore,
  'stories' | 'load' | 'reloadIfStale'
> {
  return { stories: signal(0), load: jest.fn(), reloadIfStale: jest.fn() };
}

export function provideTrendingCountStub(
  stub: Pick<TrendingCountStore, 'stories' | 'load' | 'reloadIfStale'> = stubTrendingCount(),
): Provider {
  return { provide: TrendingCountStore, useValue: stub };
}
