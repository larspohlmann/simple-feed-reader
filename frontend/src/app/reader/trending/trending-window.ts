import { TrendingWindow } from './trending.models';

export const DEFAULT_TRENDING_WINDOW: TrendingWindow = 'day';

export function isTrendingWindow(value: string | null): value is TrendingWindow {
  return value === 'day' || value === 'week';
}
