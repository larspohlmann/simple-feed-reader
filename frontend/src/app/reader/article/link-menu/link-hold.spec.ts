import { PointerInit, dispatchPointer } from '../../../../testing/pointer-testing';
import { HOLD_SLOP_PX, LINK_HOLD_MS, LinkHold, SELECTION_BLOCK_MS } from './link-hold';

describe('LinkHold', () => {
  let parent: HTMLElement;
  let region: HTMLElement;
  let link: HTMLAnchorElement;
  let onHeld: jest.Mock;
  let hold: LinkHold;

  beforeEach(() => {
    jest.useFakeTimers();
    parent = document.createElement('div');
    region = document.createElement('div');
    region.innerHTML = '<p>Words <a href="https://a.test/x">text</a></p>';
    parent.append(region);
    document.body.append(parent);
    link = region.querySelector('a')!;
    onHeld = jest.fn();
    hold = new LinkHold(region, onHeld);
  });

  afterEach(() => {
    hold.release();
    parent.remove();
    jest.useRealTimers();
  });

  function point(type: string, init: PointerInit = {}, target: Element = link): MouseEvent {
    return dispatchPointer(target, type, init);
  }

  function dispatch(type: string, target: Element = link): Event {
    const event = new Event(type, { bubbles: true, cancelable: true });
    target.dispatchEvent(event);
    return event;
  }

  function holdLink(): void {
    point('pointerdown');
    jest.advanceTimersByTime(LINK_HOLD_MS);
  }

  const selectionBlocked = (): boolean => document.documentElement.classList.contains('link-held');

  it('reports a link held for 500 ms', () => {
    point('pointerdown');

    jest.advanceTimersByTime(499);
    expect(onHeld).not.toHaveBeenCalled();

    jest.advanceTimersByTime(1);
    expect(onHeld).toHaveBeenCalledWith(link);

    jest.advanceTimersByTime(LINK_HOLD_MS);
    expect(onHeld).toHaveBeenCalledTimes(1);
  });

  it('reports a second hold after the first', () => {
    holdLink();
    point('pointerup');
    holdLink();

    expect(onHeld).toHaveBeenCalledTimes(2);
  });

  it('counts a pen as touch', () => {
    point('pointerdown', { pointerType: 'pen' });
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).toHaveBeenCalledTimes(1);
  });

  it('ignores a mouse', () => {
    point('pointerdown', { pointerType: 'mouse' });
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).not.toHaveBeenCalled();
  });

  it('ignores a hold beside the link', () => {
    point('pointerdown', {}, region);
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).not.toHaveBeenCalled();
  });

  it('keeps waiting while the finger trembles', () => {
    point('pointerdown', { clientX: 50, clientY: 50 });
    point('pointermove', { clientX: 50 + HOLD_SLOP_PX, clientY: 50 });
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).toHaveBeenCalledTimes(1);
  });

  it.each([
    ['the finger moves more than 10 px', () => point('pointermove', { clientX: 8, clientY: 8 })],
    ['the browser takes the touch for a scroll', () => point('pointercancel')],
    [
      'a second finger lands anywhere on the page',
      () => point('pointerdown', { pointerId: 2, isPrimary: false }, document.body),
    ],
    ['it is lifted early', () => point('pointerup')],
  ])('gives up when %s', (_, interrupt) => {
    point('pointerdown');
    jest.advanceTimersByTime(LINK_HOLD_MS - 1);
    interrupt();
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).not.toHaveBeenCalled();
    expect(selectionBlocked()).toBe(false);
  });

  it('does not start with a second finger', () => {
    point('pointerdown', { pointerId: 2, isPrimary: false });
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).not.toHaveBeenCalled();
  });

  it('swallows the click that ends a hold', () => {
    const onClick = jest.fn();
    parent.addEventListener('click', onClick);
    holdLink();
    point('pointerup');

    expect(dispatch('click').defaultPrevented).toBe(true);
    expect(onClick).not.toHaveBeenCalled();
  });

  it.each(['pointerup', 'pointercancel'])('lets the next tap through after %s', (end) => {
    const onClick = jest.fn((event: Event) => event.defaultPrevented);
    parent.addEventListener('click', onClick);
    holdLink();
    point(end);
    jest.advanceTimersByTime(0);
    dispatch('click');

    expect(onClick).toHaveReturnedWith(false);
  });

  it('leaves the click of a plain tap alone', () => {
    const onClick = jest.fn((event: Event) => event.defaultPrevented);
    parent.addEventListener('click', onClick);
    point('pointerdown');
    point('pointerup');
    dispatch('click');

    expect(onClick).toHaveReturnedWith(false);
  });

  it("keeps the rest of a held touch from the article's swipe", () => {
    const onMove = jest.fn();
    parent.addEventListener('touchmove', onMove);

    point('pointerdown');
    expect(dispatch('touchmove').defaultPrevented).toBe(false);
    expect(onMove).toHaveBeenCalledTimes(1);

    jest.advanceTimersByTime(LINK_HOLD_MS);
    expect(dispatch('touchmove').defaultPrevented).toBe(true);
    expect(onMove).toHaveBeenCalledTimes(1);

    point('pointerup');
    jest.advanceTimersByTime(0);
    dispatch('touchmove');
    expect(onMove).toHaveBeenCalledTimes(2);
  });

  it('may cancel a touchmove, so it registers as non-passive', () => {
    const listen = jest.spyOn(region, 'addEventListener');
    const other = new LinkHold(region, onHeld);

    expect(listen).toHaveBeenCalledWith(
      'touchmove',
      expect.any(Function),
      expect.objectContaining({ passive: false }),
    );
    other.release();
  });

  it("prevents the touch context menu on a link and leaves a mouse's alone", () => {
    point('pointerdown');
    expect(point('contextmenu').defaultPrevented).toBe(true);
    jest.advanceTimersByTime(LINK_HOLD_MS);
    expect(point('contextmenu').defaultPrevented).toBe(true);
    point('pointerup');
    jest.advanceTimersByTime(0);

    point('pointerdown', { pointerType: 'mouse' });
    expect(point('contextmenu', { pointerType: 'mouse' }).defaultPrevented).toBe(false);
  });

  it("leaves Safari's mouse context menu alone, which names no pointer type", () => {
    point('pointerdown', { pointerType: 'mouse' });

    expect(dispatch('contextmenu').defaultPrevented).toBe(false);
  });

  it.each(['pointerup', 'pointercancel'])(
    'stops all text selection while a link is held, until 300 ms after %s',
    (end) => {
      point('pointerdown');
      expect(selectionBlocked()).toBe(false);
      jest.advanceTimersByTime(LINK_HOLD_MS);
      expect(selectionBlocked()).toBe(true);
      jest.advanceTimersByTime(5_000);
      expect(selectionBlocked()).toBe(true);

      point(end);
      jest.advanceTimersByTime(SELECTION_BLOCK_MS - 1);
      expect(selectionBlocked()).toBe(true);
      jest.advanceTimersByTime(1);
      expect(selectionBlocked()).toBe(false);
    },
  );

  it('does not stop text selection after a plain tap', () => {
    point('pointerdown');
    point('pointerup');

    expect(selectionBlocked()).toBe(false);
  });

  it('ends the hold with the finger that made it', () => {
    holdLink();
    point('pointerup', { pointerId: 2, isPrimary: false });
    jest.advanceTimersByTime(SELECTION_BLOCK_MS);

    expect(selectionBlocked()).toBe(true);
  });

  describe('when the lift never arrives', () => {
    function tapElsewhere(): jest.Mock {
      const onClick = jest.fn((event: Event) => event.defaultPrevented);
      document.body.addEventListener('click', onClick, { once: true });
      point('pointerdown', { pointerId: 2 }, document.body);
      expect(selectionBlocked()).toBe(false);
      point('pointerup', { pointerId: 2 }, document.body);
      document.body.dispatchEvent(new Event('click', { bubbles: true, cancelable: true }));
      return onClick;
    }

    it('ends the hold with the next touch, whose tap works', () => {
      holdLink();

      expect(tapElsewhere()).toHaveReturnedWith(false);
    });

    it('ends it after the region was replaced under the finger', () => {
      holdLink();
      region.innerHTML = '<p>Other words</p>';

      expect(tapElsewhere()).toHaveReturnedWith(false);
    });

    it('keeps the hold while a second finger joins it', () => {
      holdLink();
      point('pointerdown', { pointerId: 2, isPrimary: false }, document.body);

      expect(selectionBlocked()).toBe(true);
    });

    it('can hold the next link right away', () => {
      holdLink();
      point('pointerdown', { pointerId: 2 });
      jest.advanceTimersByTime(LINK_HOLD_MS);

      expect(onHeld).toHaveBeenCalledTimes(2);
    });
  });

  it.each([
    ['the link is removed', () => link.remove()],
    ['the region is replaced', () => (region.innerHTML = '<p>Other words</p>')],
  ])('reports nothing when %s before 500 ms', (_, change) => {
    point('pointerdown');
    change();
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(onHeld).not.toHaveBeenCalled();
    expect(selectionBlocked()).toBe(false);
    expect(dispatch('click', region).defaultPrevented).toBe(false);
  });

  it('leaves the hold of another region alone when it is released', () => {
    const other = new LinkHold(document.createElement('div'), jest.fn());
    holdLink();
    other.release();

    expect(selectionBlocked()).toBe(true);
  });

  it('releases its listeners and its timer', () => {
    point('pointerdown');
    hold.release();
    jest.advanceTimersByTime(LINK_HOLD_MS);
    holdLink();

    expect(onHeld).not.toHaveBeenCalled();
  });

  it.each([
    ['during a hold', () => undefined],
    ['right after one', () => point('pointerup')],
  ])('frees text selection and clicks when released %s', (_, before) => {
    holdLink();
    before();
    hold.release();

    expect(selectionBlocked()).toBe(false);
    expect(dispatch('click').defaultPrevented).toBe(false);
  });
});
