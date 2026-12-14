import { ScrollHost } from './scroll-host';
import { LANDING_GIVES_UP_AFTER_MS, bounceOnArrival } from './scroll-landing';

class FakeScroller {
  scrollTop = 900;
  readonly clientHeight = 800;
  readonly scrollHeight = 5000;
  private listener: (() => void) | null = null;

  listen(listener: () => void): () => void {
    this.listener = listener;
    return () => (this.listener = null);
  }

  scrollTo(top: number): void {
    this.scrollTop = top;
    this.listener?.();
  }

  get listening(): boolean {
    return this.listener !== null;
  }
}

describe('bounceOnArrival (#2932, #2935)', () => {
  let scroller: FakeScroller;
  let target: HTMLElement;
  let animate: jest.Mock;

  beforeEach(() => {
    scroller = new FakeScroller();
    target = document.createElement('div');
    target.style.setProperty('--spring-impulse', 'linear(0, 1, 0)');
    target.style.setProperty('--spring-duration', '0.53s');
    target.style.setProperty('--space-5', '1.5rem');
    animate = jest.fn();
    target.animate = animate;
  });

  const watch = (destination: number) =>
    bounceOnArrival(scroller as unknown as ScrollHost, target, destination);

  const expectDipBy = (depth: string) =>
    expect(animate).toHaveBeenCalledWith(
      [{ transform: 'translateY(0)' }, { transform: `translateY(${depth})` }],
      { duration: 530, easing: 'linear(0, 1, 0)' },
    );

  it('dips the content down on the spring impulse once a jump up lands', () => {
    watch(0);
    scroller.scrollTo(400);
    expect(animate).not.toHaveBeenCalled();

    scroller.scrollTo(0);

    expect(animate).toHaveBeenCalledTimes(1);
    expectDipBy('1.5rem');
    expect(scroller.listening).toBe(false);
  });

  it('dips the content up once a jump down lands on its heading', () => {
    watch(2400);
    scroller.scrollTo(1800);
    expect(animate).not.toHaveBeenCalled();

    scroller.scrollTo(2400);

    expectDipBy('calc(-1 * 1.5rem)');
  });

  it('lands at the bottom when the destination lies past the end of the scroll', () => {
    watch(4900);

    scroller.scrollTo(4200);

    expect(animate).toHaveBeenCalledTimes(1);
  });

  it('counts a landing within a pixel of the destination', () => {
    watch(2400);

    scroller.scrollTo(2399.5);

    expect(animate).toHaveBeenCalledTimes(1);
  });

  it('stands down when the user scrolls back the other way', () => {
    watch(0);
    scroller.scrollTo(400);
    scroller.scrollTo(450);
    scroller.scrollTo(0);

    expect(animate).not.toHaveBeenCalled();
    expect(scroller.listening).toBe(false);
  });

  it('stands down when the scroll never arrives', () => {
    jest.useFakeTimers();
    try {
      watch(0);
      jest.advanceTimersByTime(LANDING_GIVES_UP_AFTER_MS);
      scroller.scrollTo(0);

      expect(animate).not.toHaveBeenCalled();
      expect(scroller.listening).toBe(false);
    } finally {
      jest.useRealTimers();
    }
  });

  it('stands down when cancelled', () => {
    const cancel = watch(0);
    cancel();
    scroller.scrollTo(0);

    expect(animate).not.toHaveBeenCalled();
  });

  it('does not watch a scroller already at its destination', () => {
    scroller.scrollTop = 0;
    watch(0);

    expect(scroller.listening).toBe(false);
  });

  it('skips the dip where the browser rejects the linear() easing', () => {
    animate.mockImplementation(() => {
      throw new TypeError('invalid easing');
    });
    watch(0);

    expect(() => scroller.scrollTo(0)).not.toThrow();
  });
});
