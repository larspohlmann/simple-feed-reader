import {
  PAGE_ENTERED_CLASS,
  PAGE_LANDING_CLASS,
  PAGE_MOVING_CLASS,
  PAGE_PINNED_CLASS,
  PAGE_PIN_TOP,
  PageLayer,
} from './page-layer';

describe('PageLayer', () => {
  const element = document.createElement('section');

  afterEach(() => {
    jest.restoreAllMocks();
    element.className = '';
    element.removeAttribute('style');
  });

  /** The layer's box starts `documentTop` down the document while the page sits at `pageTop`. */
  function showsAt(documentTop: number, pageTop: number): void {
    jest
      .spyOn(element, 'getBoundingClientRect')
      .mockReturnValue({ top: documentTop - pageTop } as DOMRect);
  }

  it('starts in the flow', () => {
    const layer = new PageLayer(element);
    expect(layer.pinned).toBe(false);
    expect(layer.pinnedTop).toBe(0);
    expect(element.classList).not.toContain(PAGE_PINNED_CLASS);
  });

  it('pins where it shows, shifted by how far the page had scrolled into it', () => {
    showsAt(100, 1200);
    const layer = new PageLayer(element);

    layer.pinAt(1200);

    expect(layer.pinned).toBe(true);
    expect(layer.pinnedTop).toBe(1200);
    expect(element.classList).toContain(PAGE_PINNED_CLASS);
    expect(element.style.getPropertyValue(PAGE_PIN_TOP)).toBe('1100px');
  });

  it('moves its pin on a write, at once', () => {
    showsAt(100, 1200);
    const layer = new PageLayer(element);
    layer.pinAt(1200);

    layer.moveTo(900);

    expect(layer.pinnedTop).toBe(900);
    expect(element.style.getPropertyValue(PAGE_PIN_TOP)).toBe('800px');
  });

  it('only moves its pin when pinned again, keeping where its box started', () => {
    showsAt(100, 1200);
    const layer = new PageLayer(element);
    layer.pinAt(1200);
    showsAt(-1000, 0);

    layer.pinAt(900);

    expect(layer.pinnedTop).toBe(900);
    expect(element.style.getPropertyValue(PAGE_PIN_TOP)).toBe('800px');
  });

  it('ignores a write while in the flow', () => {
    const layer = new PageLayer(element);
    layer.moveTo(900);
    expect(layer.pinned).toBe(false);
    expect(element.style.getPropertyValue(PAGE_PIN_TOP)).toBe('');
  });

  it('returns its offset as it goes back into the flow', () => {
    showsAt(0, 1200);
    const layer = new PageLayer(element);
    layer.pinAt(1200);

    expect(layer.unpin()).toBe(1200);

    expect(layer.pinned).toBe(false);
    expect(element.classList).not.toContain(PAGE_PINNED_CLASS);
    expect(element.style.getPropertyValue(PAGE_PIN_TOP)).toBe('');
  });

  it('marks itself moving until it settles (#2459)', () => {
    const layer = new PageLayer(element);

    layer.startMoving();
    expect(element.classList).toContain(PAGE_MOVING_CLASS);

    layer.stopMoving();
    expect(element.classList).not.toContain(PAGE_MOVING_CLASS);
  });

  it('stays entered once a layer has covered it, so coming back never replays its slide-in (#2788)', () => {
    const layer = new PageLayer(element);
    expect(element.classList).not.toContain(PAGE_ENTERED_CLASS);

    layer.pinAt(0);
    layer.unpin();

    expect(element.classList).toContain(PAGE_ENTERED_CLASS);
  });

  it('is covered from its pinning until it is back in the flow', () => {
    const layer = new PageLayer(element);
    expect(layer.covered()).toBe(false);

    layer.pinAt(0);
    expect(layer.covered()).toBe(true);

    layer.unpin();
    expect(layer.covered()).toBe(false);
  });

  it('lands uncovered and marked, still pinned, until it is in the flow (#2969)', () => {
    const layer = new PageLayer(element);
    layer.pinAt(900);

    layer.land();

    expect(layer.pinnedTop).toBe(900);
    expect(layer.covered()).toBe(false);
    expect(element.classList).toContain(PAGE_LANDING_CLASS);

    layer.unpin();
    expect(element.classList).not.toContain(PAGE_LANDING_CLASS);
  });

  it('knows how far down the document it reaches while pinned', () => {
    showsAt(100, 1200);
    Object.defineProperty(element, 'offsetHeight', { value: 5000, configurable: true });
    const layer = new PageLayer(element);

    layer.pinAt(1200);

    expect(layer.documentBottom).toBe(5100);
  });
});
