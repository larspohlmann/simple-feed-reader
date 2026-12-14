import type { ScrollHost } from './scroll-host';

/** Long enough for any native smooth scroll to the top to finish. */
export const LANDING_GIVES_UP_AFTER_MS = 3000;

/**
 * Watches a smooth scroll to the top and, when it lands, dips `target` on the spring
 * impulse (#2932): the scroll itself stays the browser's own. Returns the cancel.
 */
export function bounceOnArrivalAtTop(scroller: ScrollHost, target: HTMLElement): () => void {
  let lastTop = scroller.scrollTop;
  if (lastTop <= 0) return () => undefined;

  const stopListening = scroller.listen(() => {
    const top = scroller.scrollTop;
    if (top <= 0) {
      cancel();
      dip(target);
    } else if (top > lastTop) {
      cancel();
    } else {
      lastTop = top;
    }
  });
  const timer = setTimeout(() => cancel(), LANDING_GIVES_UP_AFTER_MS);

  function cancel(): void {
    stopListening();
    clearTimeout(timer);
  }

  return cancel;
}

function dip(target: HTMLElement): void {
  const style = getComputedStyle(target);
  const depth = style.getPropertyValue('--space-5').trim();
  try {
    target.animate([{ transform: 'translateY(0)' }, { transform: `translateY(${depth})` }], {
      duration: parseFloat(style.getPropertyValue('--spring-duration')) * 1000,
      easing: style.getPropertyValue('--spring-impulse').trim(),
    });
  } catch (error) {
    // A browser without linear() rejects the easing; it lands without the dip.
    if (!(error instanceof TypeError)) throw error;
  }
}
