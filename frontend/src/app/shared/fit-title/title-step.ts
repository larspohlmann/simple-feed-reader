export const TITLE_LINES = 3;

/** The first step whose title fits TITLE_LINES, else the smallest, which is not counted. */
export function pickTitleStep(smallerSizes: number, countLines: (step: number) => number): number {
  let step = 0;
  while (step < smallerSizes && countLines(step) > TITLE_LINES) step++;
  return step;
}
