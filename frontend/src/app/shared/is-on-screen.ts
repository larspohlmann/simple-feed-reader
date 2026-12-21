/** Whether any part of a box's height is within the window. */
export function isOnScreen({ top, bottom }: Pick<DOMRect, 'top' | 'bottom'>): boolean {
  return bottom > 0 && top < window.innerHeight;
}
