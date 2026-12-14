import { ScrollHost } from './scroll-host';
import { LANDING_GIVES_UP_AFTER_MS, bounceOnArrivalAtTop } from './top-landing';

class FakeScroller {
  scrollTop = 900;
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

describe('bounceOnArrivalAtTop (#2932)', () => {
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

  const watch = () => bounceOnArrivalAtTop(scroller as unknown as ScrollHost, target);

  it('dips the content on the spring impulse once the scroll reaches the top', () => {
    watch();
    scroller.scrollTo(400);
    expect(animate).not.toHaveBeenCalled();

    scroller.scrollTo(0);

    expect(animate).toHaveBeenCalledTimes(1);
    expect(animate).toHaveBeenCalledWith(
      [{ transform: 'translateY(0)' }, { transform: 'translateY(1.5rem)' }],
      { duration: 530, easing: 'linear(0, 1, 0)' },
    );
    expect(scroller.listening).toBe(false);
  });

  it('stands down when the user scrolls back down on the way up', () => {
    watch();
    scroller.scrollTo(400);
    scroller.scrollTo(450);
    scroller.scrollTo(0);

    expect(animate).not.toHaveBeenCalled();
    expect(scroller.listening).toBe(false);
  });

  it('stands down when the scroll never arrives', () => {
    jest.useFakeTimers();
    try {
      watch();
      jest.advanceTimersByTime(LANDING_GIVES_UP_AFTER_MS);
      scroller.scrollTo(0);

      expect(animate).not.toHaveBeenCalled();
      expect(scroller.listening).toBe(false);
    } finally {
      jest.useRealTimers();
    }
  });

  it('stands down when cancelled', () => {
    const cancel = watch();
    cancel();
    scroller.scrollTo(0);

    expect(animate).not.toHaveBeenCalled();
  });

  it('does not watch a scroller already at the top', () => {
    scroller.scrollTop = 0;
    watch();

    expect(scroller.listening).toBe(false);
  });

  it('skips the dip where the browser rejects the linear() easing', () => {
    animate.mockImplementation(() => {
      throw new TypeError('invalid easing');
    });
    watch();

    expect(() => scroller.scrollTo(0)).not.toThrow();
  });
});
