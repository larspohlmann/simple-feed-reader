/** `sizes` values: the rendered width of each image block, read off its CSS (docs/design-language.md). */

export const FULL_COLUMN_SIZES = '(max-width: 728px) calc(100vw - 24px), 680px';
export const SPLIT_SIDE_IMAGE_SIZES = '(max-width: 728px) calc(38vw - 18px), 259px';
export const COVER_BOX_SIZES = '132px';
export const MINI_CARD_THUMB_SIZES = '104px';

/** A backdrop crops to the card's height (5:4 of its width on a phone, 2:3 on desktop), so the
 *  file has to cover the uncropped picture's width. */
export function backdropSizes(ratio: number): string {
  const phoneFactor = Math.max(1, Math.round(125 * ratio) / 100);
  const desktopWidth = Math.max(680, Math.ceil((680 * ratio) / 1.5));
  return `(max-width: 728px) calc((100vw - 24px) * ${phoneFactor}), ${desktopWidth}px`;
}
