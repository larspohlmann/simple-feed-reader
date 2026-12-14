const COLLAPSED = 'collapsed';

interface Riser {
  readonly row: HTMLElement;
  readonly before: number;
}

/**
 * Once a leaving slot has faded, collapses it in one layout and glides the rows below up from
 * where they were on the glide spring (#2948): a transform, not a per-frame layout. Returns the removal.
 */
export function closeLeavingGaps(rows: HTMLElement, reduceMotion: boolean): () => void {
  const glides = new WeakMap<Element, Animation>();
  const onEnd = (event: AnimationEvent): void => {
    const slot = fadedSlot(event);
    if (slot === null) return;
    if (reduceMotion) slot.classList.add(COLLAPSED);
    else collapseAndGlide(slot, glides);
  };
  const onStart = (event: AnimationEvent): void => fadedSlot(event)?.classList.remove(COLLAPSED);
  rows.addEventListener('animationend', onEnd);
  rows.addEventListener('animationstart', onStart);
  return () => {
    rows.removeEventListener('animationend', onEnd);
    rows.removeEventListener('animationstart', onStart);
  };
}

/** The slot whose fade the event reports; emulated encapsulation prefixes the keyframes' name. */
function fadedSlot(event: AnimationEvent): Element | null {
  const target = event.target as Element;
  const isFade = target.classList.contains('row-slot') && event.animationName.endsWith('row-leave');
  return isFade ? target : null;
}

function collapseAndGlide(slot: Element, glides: WeakMap<Element, Animation>): void {
  const risers = risersAfter(slot);
  risers.forEach(({ row }) => glides.get(row)?.cancel());
  slot.classList.add(COLLAPSED);
  if (risers.length === 0) return;

  const style = getComputedStyle(risers[0].row);
  const timing = {
    duration: parseFloat(style.getPropertyValue('--spring-glide-duration')) * 1000,
    easing: style.getPropertyValue('--spring-glide').trim(),
  };
  const rises = risers.map(({ row, before }) => before - row.getBoundingClientRect().top);
  risers.forEach(({ row }, index) => {
    const from = { transform: `translateY(${rises[index]}px)` };
    glides.set(row, row.animate([from, { transform: 'none' }], timing));
  });
}

/** The rows after the slot that are on screen now or will be once its gap, the gap between rows included, closes. */
function risersAfter(slot: Element): Riser[] {
  const first = slot.nextElementSibling;
  if (first === null) return [];
  const slotTop = slot.getBoundingClientRect().top;
  const reach =
    (slot.ownerDocument.defaultView?.innerHeight ?? 0) +
    first.getBoundingClientRect().top -
    slotTop;
  const risers: Riser[] = [];
  for (let row: Element | null = first; row !== null; row = row.nextElementSibling) {
    const before = row.getBoundingClientRect().top;
    if (before >= reach) break;
    if (row instanceof HTMLElement) risers.push({ row, before });
  }
  return risers;
}
