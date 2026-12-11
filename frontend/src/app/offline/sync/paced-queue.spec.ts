import { PACE_WINDOW_MS, PacedQueue, READER_PER_WINDOW } from './paced-queue';

describe('PacedQueue', () => {
  beforeEach(() => jest.useFakeTimers());
  afterEach(() => jest.useRealTimers());

  it('lets a window full through and holds the next until the first leaves the window', async () => {
    const queue = new PacedQueue(READER_PER_WINDOW, PACE_WINDOW_MS);
    for (let index = 0; index < READER_PER_WINDOW; index++) await queue.next();
    let released = false;
    void queue.next().then(() => (released = true));

    await jest.advanceTimersByTimeAsync(PACE_WINDOW_MS - 1);
    expect(released).toBe(false);

    await jest.advanceTimersByTimeAsync(1);
    expect(released).toBe(true);
  });

  it('counts the window on the clock it is given', async () => {
    let now = 0;
    const queue = new PacedQueue(1, 1_000, () => now);
    await queue.next();
    now = 1_000;
    let released = false;
    void queue.next().then(() => (released = true));

    await jest.advanceTimersByTimeAsync(0);
    expect(released).toBe(true);
  });

  it('keeps the limit for callers waiting at the same time', async () => {
    const queue = new PacedQueue(1, 1_000);
    await queue.next();
    let releasedCount = 0;
    void queue.next().then(() => releasedCount++);
    void queue.next().then(() => releasedCount++);

    await jest.advanceTimersByTimeAsync(1_000);
    expect(releasedCount).toBe(1);

    await jest.advanceTimersByTimeAsync(1_000);
    expect(releasedCount).toBe(2);
  });
});
