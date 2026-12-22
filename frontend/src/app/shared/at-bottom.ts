type ScrollMetrics = Pick<Element, 'scrollTop' | 'clientHeight' | 'scrollHeight'>;

/** Whether the scroller is at (within `tolerance` of) its end. */
export function atBottom(metrics: ScrollMetrics, tolerance = 2): boolean {
  return metrics.scrollTop + metrics.clientHeight >= metrics.scrollHeight - tolerance;
}
