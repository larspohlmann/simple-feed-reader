import { dipOnSpring } from '../../../shared/scroll-host/scroll-landing';

const ROW_LEAVE_ANIMATION = 'row-leave';

/** The collapse that closes a leaving slot's gap; emulated encapsulation prefixes the keyframes' name. */
export function isRowLeave(animationName: string): boolean {
  return animationName === ROW_LEAVE_ANIMATION || animationName.endsWith(`_${ROW_LEAVE_ANIMATION}`);
}

/** Settles the rows that just rose into a collapsed slot's gap (#2941); off-screen ones are left alone. */
export function settleRowsBelow(slot: Element): void {
  const screenBottom = slot.ownerDocument.defaultView?.innerHeight ?? 0;
  for (let row = slot.nextElementSibling; row !== null; row = row.nextElementSibling) {
    if (row.getBoundingClientRect().top >= screenBottom) return;
    if (row instanceof HTMLElement) dipOnSpring(row, true);
  }
}
