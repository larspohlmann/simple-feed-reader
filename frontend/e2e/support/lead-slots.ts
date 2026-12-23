import type { Page } from '@playwright/test';

/** An element an icon-lead strut rule selects, as it renders. `alone`: marked by `alone()`. */
export interface SlotReport {
  selector: string;
  alone: boolean;
  strutContent: string;
  strutBlockSize: number;
  capHeight: number;
  display: string;
  alignSelf: string;
  /** Inferred: the row's `align-items` is not `baseline`. */
  hasText: boolean;
  expected: string[];
}

/** Runs in the page: the slot selector of every `::before { block-size: var(--icon-lead-cap) }` rule, in
 *  every sheet and every grouping rule whose media and supports conditions hold. */
function collectSlotSelectors(): string[] {
  const STRUT = '::before';
  const splitSelectorList = (list: string): string[] => {
    const selectors: string[] = [];
    let depth = 0;
    let start = 0;
    [...list].forEach((character, index) => {
      if ('(['.includes(character)) depth++;
      else if (')]'.includes(character)) depth--;
      else if (character === ',' && depth === 0) {
        selectors.push(list.slice(start, index).trim());
        start = index + 1;
      }
    });
    selectors.push(list.slice(start).trim());
    return selectors;
  };
  const holds = (rule: CSSRule): boolean => {
    if (rule instanceof CSSMediaRule) return matchMedia(rule.media.mediaText).matches;
    if (rule instanceof CSSSupportsRule) return CSS.supports(rule.conditionText);
    return true;
  };
  const slotSelectors = new Set<string>();
  const collect = (rules: CSSRuleList): void => {
    for (const rule of rules) {
      if (rule instanceof CSSStyleRule) {
        if (rule.style.getPropertyValue('block-size').trim() !== 'var(--icon-lead-cap)') continue;
        splitSelectorList(rule.selectorText)
          .filter((selector) => selector.endsWith(STRUT))
          .forEach((selector) => slotSelectors.add(selector.slice(0, -STRUT.length)));
      } else if (rule instanceof CSSGroupingRule && holds(rule)) {
        collect(rule.cssRules);
      }
    }
  };
  for (const sheet of [...document.styleSheets, ...document.adoptedStyleSheets]) {
    try {
      collect(sheet.cssRules);
    } catch {
      // A cross-origin sheet hides its rules, and no strut lives in one.
    }
  }
  return [...slotSelectors];
}

/** Runs in the page: each rendered element the selectors pick, once, with its strut and the cap. */
function readSlots({
  selectors,
  expected,
}: {
  selectors: string[];
  expected: string[];
}): SlotReport[] {
  const reported = new Set<Element>();
  const reports: SlotReport[] = [];
  for (const selector of selectors) {
    for (const slot of document.querySelectorAll(selector)) {
      if (reported.has(slot) || slot.getClientRects().length === 0) continue;
      reported.add(slot);
      const style = getComputedStyle(slot);
      const strut = getComputedStyle(slot, '::before');
      const row = slot.parentElement;
      reports.push({
        selector,
        alone: style.getPropertyValue('--icon-lead-alone').trim() === '1',
        strutContent: strut.content,
        strutBlockSize: parseFloat(strut.blockSize) || 0,
        capHeight: parseFloat(getComputedStyle(row ?? slot).getPropertyValue('--icon-lead-cap')),
        display: style.display,
        alignSelf: style.alignSelf,
        hasText: !!row && getComputedStyle(row).alignItems !== 'baseline',
        expected: expected.filter((candidate) => slot.matches(candidate)),
      });
    }
  }
  return reports;
}

/** Every icon-lead slot on the page, found by its strut rule rather than listed; `expected` names the
 *  selectors each slot is reported as matching. */
export async function findLeadSlots(page: Page, expected: string[] = []): Promise<SlotReport[]> {
  const selectors = await page.evaluate(collectSlotSelectors);
  return page.evaluate(readSlots, { selectors, expected });
}
