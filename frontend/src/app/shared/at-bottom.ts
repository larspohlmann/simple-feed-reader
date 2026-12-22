const END_TOLERANCE_PX = 2;

type ScrollMetrics = Pick<Element, 'scrollTop' | 'clientHeight' | 'scrollHeight'>;

/** Whether the scroller is at its end, give or take a rounding error. */
export function atBottom(metrics: ScrollMetrics): boolean {
  return metrics.scrollTop + metrics.clientHeight >= metrics.scrollHeight - END_TOLERANCE_PX;
}
