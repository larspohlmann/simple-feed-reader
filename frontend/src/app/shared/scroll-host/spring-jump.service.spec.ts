import { TestBed } from '@angular/core/testing';
import { ScrollHost } from './scroll-host';
import { SpringJump } from './spring-jump.service';

const FRAME_MS = 1;
const SPRING_LAUNCH_PX_PER_MS = 24 * 0.0414;

class FakeScroller {
  readonly clientHeight = 800;
  readonly scrollHeight = 20_000;
  readonly scrollTo = jest.fn();
  readonly tops: number[] = [];

  constructor(private top: number) {}

  get scrollTop(): number {
    return this.top;
  }

  set scrollTop(top: number) {
    this.top = top;
    this.tops.push(top);
  }
}

describe('SpringJump (#2932, #2935, #2970)', () => {
  const realCss = window.CSS;
  const realMatchMedia = window.matchMedia;
  let content: HTMLElement;
  let dip: { startTime: number | null };
  let animate: jest.Mock;
  let frames: Map<number, FrameRequestCallback>;
  let now: number;

  beforeEach(() => {
    stubLinearEasing(true);
    content = document.createElement('div');
    content.style.setProperty('--spring-impulse', 'linear(0, 1, 0)');
    content.style.setProperty('--spring-duration', '0.53s');
    content.style.setProperty('--space-5', '24px');
    dip = { startTime: null };
    animate = jest.fn(() => dip);
    content.animate = animate;

    frames = new Map();
    now = 1000;
    let lastHandle = 0;
    jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => {
      frames.set(++lastHandle, callback);
      return lastHandle;
    });
    jest
      .spyOn(window, 'cancelAnimationFrame')
      .mockImplementation((handle) => void frames.delete(handle));
    TestBed.configureTestingModule({ providers: [SpringJump] });
  });

  afterEach(() => {
    jest.restoreAllMocks();
    Object.defineProperty(window, 'CSS', { configurable: true, writable: true, value: realCss });
    window.matchMedia = realMatchMedia;
  });

  function stubLinearEasing(supported: boolean): void {
    Object.defineProperty(window, 'CSS', {
      configurable: true,
      writable: true,
      value: { supports: () => supported },
    });
  }

  function startJump(from: number, destination: number): FakeScroller {
    const scroller = new FakeScroller(from);
    TestBed.inject(SpringJump).start(scroller as unknown as ScrollHost, content, destination);
    return scroller;
  }

  function playFrame(): void {
    const due = [...frames.values()];
    frames.clear();
    due.forEach((callback) => callback(now));
    now += FRAME_MS;
  }

  function playToEnd(): void {
    while (frames.size > 0) playFrame();
  }

  function depthOfDip(): number {
    const [, struck] = animate.mock.calls[0][0] as { transform: string }[];
    return parseFloat(struck.transform.replace('translateY(', ''));
  }

  /** The speed over the last whole frame, the closest a viewer sees to the arrival speed. */
  function lastSpeed(scroller: FakeScroller): number {
    const [before, after] = scroller.tops.slice(-2);
    return (after - before) / FRAME_MS;
  }

  it('arrives at the top still moving at the speed the dip launches with', () => {
    const scroller = startJump(5000, 0);
    playToEnd();

    expect(scroller.scrollTop).toBe(0);
    expect(-lastSpeed(scroller)).toBeCloseTo(SPRING_LAUNCH_PX_PER_MS, 1);
    expect(depthOfDip()).toBeCloseTo(24);
  });

  it('dips the content up after a jump down', () => {
    const scroller = startJump(0, 5000);
    playToEnd();

    expect(scroller.scrollTop).toBe(5000);
    expect(depthOfDip()).toBeCloseTo(-24);
  });

  it('dips less after a short jump, which arrives slower', () => {
    const scroller = startJump(50, 0);
    playToEnd();

    expect(depthOfDip()).toBeLessThan(8);
    expect(depthOfDip()).toBeCloseTo(-lastSpeed(scroller) / 0.0414, 0);
  });

  it.each([30, 200, 1000, 15_000])('never turns round on the way from %d', (from) => {
    const { tops } = startJump(from, 0);
    playToEnd();

    expect(tops).toEqual([...tops].sort((left, right) => right - left));
  });

  it('starts the dip at the moment of arrival, not on the frame after it', () => {
    startJump(1010, 0);
    const startedAt = now;
    playToEnd();

    expect(dip.startTime).toBeCloseTo(startedAt + 360.6);
    expect(animate).toHaveBeenCalledWith(expect.anything(), {
      duration: 530,
      easing: 'linear(0, 1, 0)',
    });
  });

  it('lands at the bottom when the destination lies past the end of the scroll', () => {
    const scroller = startJump(18_000, 19_900);
    playToEnd();

    expect(scroller.scrollTop).toBe(19_200);
  });

  it.each(['wheel', 'pointerdown', 'keydown'])('gives way to the user on %s', (type) => {
    const scroller = startJump(5000, 0);
    playFrame();
    playFrame();
    const top = scroller.scrollTop;

    window.dispatchEvent(new Event(type));
    playToEnd();

    expect(scroller.scrollTop).toBe(top);
    expect(animate).not.toHaveBeenCalled();
  });

  it('replaces a jump still under way', () => {
    startJump(5000, 0);
    playFrame();
    startJump(3000, 0);
    playToEnd();

    expect(animate).toHaveBeenCalledTimes(1);
  });

  it('stops with the component that owns it', () => {
    startJump(5000, 0);
    TestBed.resetTestingModule();

    expect(frames.size).toBe(0);
  });

  it('stays put when already at the destination', () => {
    startJump(0, 0);

    expect(frames.size).toBe(0);
  });

  it('brakes to a stop without a dip where the browser lacks linear()', () => {
    stubLinearEasing(false);
    const scroller = startJump(5000, 0);
    playToEnd();

    expect(scroller.scrollTop).toBe(0);
    expect(-lastSpeed(scroller)).toBeLessThan(SPRING_LAUNCH_PX_PER_MS / 2);
    expect(animate).not.toHaveBeenCalled();
  });

  it('goes there at once under reduced motion', () => {
    window.matchMedia = jest.fn(() => ({ matches: true })) as unknown as typeof window.matchMedia;
    const scroller = startJump(5000, 0);

    expect(scroller.scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'auto' });
    expect(frames.size).toBe(0);
  });
});
