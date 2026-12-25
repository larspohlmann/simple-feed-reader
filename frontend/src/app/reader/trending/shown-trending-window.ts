import { computed, inject, Signal } from '@angular/core';
import { trendingWindowOf } from '../query/query';
import { TrendingWindow } from './trending.models';
import { ListContext } from '../state/list-context';

export function injectShownTrendingWindow(): Signal<TrendingWindow | null> {
  const list = inject(ListContext, { optional: true });
  return computed(() => {
    const selection = list?.selection();
    return selection ? trendingWindowOf(selection) : null;
  });
}
