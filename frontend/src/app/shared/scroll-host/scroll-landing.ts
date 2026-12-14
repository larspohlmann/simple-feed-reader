import type { ScrollHost } from './scroll-host';

/** Long enough for any native smooth scroll to finish. */
export const LANDING_GIVES_UP_AFTER_MS = 3000;

/** Sub-pixel scroll positions land a fraction short of a whole-pixel destination. */
const ARRIVAL_SLACK_PX = 1;

/**
 * Watches a smooth scroll to `destination` and, when it lands, dips `target` on the spring
 * impulse the way the content was travelling (#2932, #2935): the scroll stays the browser's
 * own. Returns the cancel.
 */
export function bounceOnArrival(
  scroller: ScrollHost,
  target: HTMLElement,
  destination: number,
): () => void {
  const end = Math.min(Math.max(0, destination), scroller.scrollHeight - scroller.clientHeight);
  let lastTop = scroller.scrollTop;
  if (Math.abs(end - lastTop) <= ARRIVAL_SLACK_PX) return () => undefined;
  const travelsDown = end > lastTop;

  const stopListening = scroller.listen(() => {
    const top = scroller.scrollTop;
    if (Math.abs(end - top) <= ARRIVAL_SLACK_PX || travelsDown === top > end) {
      cancel();
      dipOnSpring([target], travelsDown);
    } else if (travelsDown ? top < lastTop : top > lastTop) {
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

/** The spring's overshoot on content that just stopped, carrying on the way it moved. */
export function dipOnSpring(targets: readonly HTMLElement[], movedUp: boolean): void {
  if (targets.length === 0) return;
  const style = getComputedStyle(targets[0]);
  const space = style.getPropertyValue('--space-5').trim();
  const depth = movedUp ? `calc(-1 * ${space})` : space;
  const timing = {
    duration: parseFloat(style.getPropertyValue('--spring-duration')) * 1000,
    easing: style.getPropertyValue('--spring-impulse').trim(),
  };
  try {
    for (const target of targets) {
      target.animate(
        [{ transform: 'translateY(0)' }, { transform: `translateY(${depth})` }],
        timing,
      );
    }
  } catch (error) {
    // A browser without linear() rejects the easing; it lands without the dip.
    if (!(error instanceof TypeError)) throw error;
  }
}
