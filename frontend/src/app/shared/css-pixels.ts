/** A computed length as a number, 0 for `normal` and for none. */
export function cssPixels(length: string): number {
  return parseFloat(length) || 0;
}
