export type TitleStep = 0 | 1 | 2 | 3;

export const TITLE_LINES = 3;

/** The first step whose title fits TITLE_LINES, else the smallest. */
export function pickTitleStep(countLines: (step: TitleStep) => number): TitleStep {
  const roomierSteps: readonly TitleStep[] = [0, 1, 2];
  return roomierSteps.find((step) => countLines(step) <= TITLE_LINES) ?? 3;
}
