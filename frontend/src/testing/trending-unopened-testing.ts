import { Provider, signal } from '@angular/core';
import { TrendingUnopenedStore } from '../app/reader/trending/trending-unopened.store';
import { NO_TRENDING_UNOPENED } from '../app/reader/trending/trending-window';

/** A badge store that asks nothing; its `load` and `reloadIfStale` are spies a spec can assert on. */
export function stubTrendingUnopened(): Pick<
  TrendingUnopenedStore,
  'unopened' | 'load' | 'reloadIfStale'
> {
  return { unopened: signal(NO_TRENDING_UNOPENED), load: jest.fn(), reloadIfStale: jest.fn() };
}

export function provideTrendingUnopenedStub(
  stub: Pick<TrendingUnopenedStore, 'unopened' | 'load' | 'reloadIfStale'> = stubTrendingUnopened(),
): Provider {
  return { provide: TrendingUnopenedStore, useValue: stub };
}
