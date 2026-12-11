import { sleep } from './rate-limited';

export const READER_PER_WINDOW = 300;
export const IMAGES_PER_WINDOW = 1500;
export const PACE_WINDOW_MS = 300_000;

/** Lets at most `maxPerWindow` callers through in any sliding `windowMs`, in the order they asked. */
export class PacedQueue {
  private readonly starts: number[] = [];
  private tail: Promise<void> = Promise.resolve();

  constructor(
    private readonly maxPerWindow: number,
    private readonly windowMs: number,
    private readonly clock: () => number = () => Date.now(),
  ) {}

  next(): Promise<void> {
    const turn = this.tail.then(() => this.takeSlot());
    this.tail = turn;
    return turn;
  }

  private async takeSlot(): Promise<void> {
    const now = this.clock();
    while (this.starts.length > 0 && this.starts[0] <= now - this.windowMs) this.starts.shift();
    if (this.starts.length < this.maxPerWindow) {
      this.starts.push(now);
      return;
    }
    await sleep(this.starts[0] + this.windowMs - now);
    return this.takeSlot();
  }
}
