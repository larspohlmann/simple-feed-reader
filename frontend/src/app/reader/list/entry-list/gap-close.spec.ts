import { closeLeavingGaps } from './gap-close';

describe('closeLeavingGaps (#2948)', () => {
  let rows: HTMLElement;
  let slot: HTMLElement;
  let below: HTMLElement;
  let animate: jest.Mock;
  let stop: () => void;

  /** Lays the row below out 120px lower while the slot above it still takes its space. */
  function layOut(): void {
    slot.getBoundingClientRect = () => ({ top: 100, height: 120 }) as DOMRect;
    below.getBoundingClientRect = () =>
      ({ top: slot.classList.contains('collapsed') ? 100 : 220, height: 80 }) as DOMRect;
  }

  function end(target: Element, animationName: string, type = 'animationend'): void {
    const event = new Event(type, { bubbles: true });
    Object.defineProperty(event, 'animationName', { value: animationName });
    target.dispatchEvent(event);
  }

  beforeEach(() => {
    rows = document.createElement('div');
    rows.innerHTML =
      '<div class="row-slot leaving"><div class="row-slot-inner"></div></div><div class="row-slot"></div>';
    document.body.appendChild(rows);
    [slot, below] = Array.from(rows.children) as HTMLElement[];
    below.style.setProperty('--spring-glide', 'linear(0, 1.015, 1)');
    below.style.setProperty('--spring-glide-duration', '0.24s');
    animate = jest.fn();
    below.animate = animate;
    layOut();
  });

  afterEach(() => {
    stop();
    rows.remove();
  });

  it('collapses the slot once its fade has ended, under the name Angular scopes it to', () => {
    stop = closeLeavingGaps(rows, false);

    end(slot, '_ngcontent-ng-c1_row-leave');

    expect(slot.classList).toContain('collapsed');
  });

  it('glides the rows below up from where they were, on the panel spring', () => {
    stop = closeLeavingGaps(rows, false);

    end(slot, 'row-leave');

    expect(animate).toHaveBeenCalledWith(
      [{ transform: 'translateY(120px)' }, { transform: 'none' }],
      { duration: 240, easing: 'linear(0, 1.015, 1)' },
    );
  });

  it('glides a row from just below the screen that the gap lifts into view, gap included', () => {
    const lifted = document.createElement('div');
    rows.appendChild(lifted);
    lifted.animate = jest.fn();
    slot.getBoundingClientRect = () => ({ top: 600, height: 100 }) as DOMRect;
    below.getBoundingClientRect = () =>
      ({ top: slot.classList.contains('collapsed') ? 600 : 720 }) as DOMRect;
    lifted.getBoundingClientRect = () =>
      ({ top: slot.classList.contains('collapsed') ? 760 : 880 }) as DOMRect;
    stop = closeLeavingGaps(rows, false);

    end(slot, 'row-leave');

    expect(lifted.animate).toHaveBeenCalledWith(
      [{ transform: 'translateY(120px)' }, { transform: 'none' }],
      expect.anything(),
    );
  });

  it.each([
    ['another animation on the slot', () => slot, 'magazine-gap-close'],
    ['the fade of something inside the row', () => slot.firstElementChild!, 'row-leave'],
  ])('leaves the gap alone when %s ends', (_case, target, animationName) => {
    stop = closeLeavingGaps(rows, false);

    end(target(), animationName);

    expect(slot.classList).not.toContain('collapsed');
    expect(animate).not.toHaveBeenCalled();
  });

  it('collapses without the glide under reduced motion', () => {
    stop = closeLeavingGaps(rows, true);

    end(slot, 'row-leave');

    expect(slot.classList).toContain('collapsed');
    expect(animate).not.toHaveBeenCalled();
  });

  it('opens the gap again when the row starts leaving anew', () => {
    stop = closeLeavingGaps(rows, false);
    end(slot, 'row-leave');

    end(slot, 'row-leave', 'animationstart');

    expect(slot.classList).not.toContain('collapsed');
  });

  it('stops listening once removed', () => {
    stop = closeLeavingGaps(rows, false);
    stop();

    end(slot, 'row-leave');

    expect(slot.classList).not.toContain('collapsed');
  });
});
