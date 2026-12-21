/** `sizes` values: the rendered width of each image block, read off its CSS (docs/design-language.md). */

export const FULL_COLUMN_SIZES = '(max-width: 728px) calc(100vw - 24px), 680px';
export const SPLIT_SIDE_IMAGE_SIZES = '(max-width: 728px) calc(38vw - 18px), 259px';
export const COVER_BOX_SIZES = '132px';
export const MINI_CARD_THUMB_SIZES = '104px';

/** A backdrop crops to the card's height (4:5 on a narrow card, 3:2 on a wide one), so the file
 *  has to cover the uncropped picture's width. */
export function backdropSizes(ratio: number): string {
  const narrowCard = phoneWidthTimes(1.25 * ratio);
  const wideCard = phoneWidthTimes(ratio / 1.5);
  const fullColumn = Math.max(680, Math.ceil((680 * ratio) / 1.5));
  return `(max-width: 520px) ${narrowCard}, (max-width: 728px) ${wideCard}, ${fullColumn}px`;
}

function phoneWidthTimes(factor: number): string {
  const roundedUp = Math.ceil(Number((factor * 100).toFixed(6))) / 100;
  return roundedUp <= 1 ? 'calc(100vw - 24px)' : `calc((100vw - 24px) * ${roundedUp})`;
}
