import type { Locator } from '@playwright/test';

/** How full the rail is, as a fraction of its height: it fills downward at every width (#435, #2038). */
export async function railFilledFraction(pane: Locator): Promise<number> {
  return pane.evaluate((element) => {
    const rail = element.querySelector('app-progress-rail')!;
    const fill = rail.querySelector('i')!;
    return fill.getBoundingClientRect().height / rail.getBoundingClientRect().height;
  });
}
