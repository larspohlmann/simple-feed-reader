import { dipOnSpring } from '../../../shared/scroll-host/scroll-landing';

/** Settles the on-screen rows that rise into a leaving slot's gap once it collapses (#2941); returns the removal. */
export function settleClosingGaps(rows: HTMLElement): () => void {
  const onAnimationEnd = (event: AnimationEvent): void => {
    const slot = event.target as Element;
    // Emulated encapsulation prefixes the keyframes' name.
    if (slot.classList.contains('row-slot') && event.animationName.endsWith('row-leave')) {
      dipOnSpring(onScreenRowsAfter(slot), true);
    }
  };
  rows.addEventListener('animationend', onAnimationEnd);
  return () => rows.removeEventListener('animationend', onAnimationEnd);
}

function onScreenRowsAfter(slot: Element): HTMLElement[] {
  const screenBottom = slot.ownerDocument.defaultView?.innerHeight ?? 0;
  const rows: HTMLElement[] = [];
  for (let row = slot.nextElementSibling; row !== null; row = row.nextElementSibling) {
    if (row.getBoundingClientRect().top >= screenBottom) break;
    if (row instanceof HTMLElement) rows.push(row);
  }
  return rows;
}
