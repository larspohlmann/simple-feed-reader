import { runConcurrently } from './run-concurrently';

interface Gate {
  promise: Promise<void>;
  open: () => void;
}

function gate(): Gate {
  let open: () => void = () => undefined;
  const promise = new Promise<void>((resolve) => (open = resolve));
  return { promise, open };
}

const settle = (): Promise<void> => new Promise((resolve) => setTimeout(resolve, 0));

describe('runConcurrently', () => {
  it('runs at most the given number at a time, starting them in order', async () => {
    const gates = Array.from({ length: 5 }, gate);
    const started: number[] = [];
    let running = 0;
    let most = 0;
    const tasks = gates.map((each, index) => async () => {
      started.push(index);
      running += 1;
      most = Math.max(most, running);
      await each.promise;
      running -= 1;
    });

    const done = runConcurrently(tasks, 2, () => true);
    await settle();
    expect(started).toEqual([0, 1]);
    gates[1].open();
    await settle();
    expect(started).toEqual([0, 1, 2]);
    gates.forEach((each) => each.open());
    await done;

    expect(started).toEqual([0, 1, 2, 3, 4]);
    expect(most).toBe(2);
  });

  it('starts nothing more once told to stop, and lets the running ones finish', async () => {
    const first = gate();
    const started: number[] = [];
    let goOn = true;
    const tasks = [0, 1, 2].map((index) => async () => {
      started.push(index);
      if (index === 0) await first.promise;
    });

    const done = runConcurrently(tasks, 1, () => goOn);
    await settle();
    goOn = false;
    first.open();
    await done;

    expect(started).toEqual([0]);
  });

  it('goes on after a task fails', async () => {
    const started: number[] = [];
    const tasks = [0, 1].map((index) => async () => {
      started.push(index);
      if (index === 0) throw new Error('failed');
    });

    await runConcurrently(tasks, 1, () => true);

    expect(started).toEqual([0, 1]);
  });

  it('finishes at once with no tasks', async () => {
    await expect(runConcurrently([], 4, () => true)).resolves.toBeUndefined();
  });
});
