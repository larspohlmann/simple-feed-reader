export const ARTICLE_WORKERS = 4;
export const IMAGE_WORKERS = 6;

export type Task = () => Promise<void>;

/** Starts `tasks` in order, at most `workers` at a time; none starts once `mayGoOn` says no, and a failed task fails alone. */
export async function runConcurrently(
  tasks: readonly Task[],
  workers: number,
  mayGoOn: () => boolean,
): Promise<void> {
  let next = 0;
  const work = async (): Promise<void> => {
    while (next < tasks.length && mayGoOn()) {
      const task = tasks[next];
      next += 1;
      await task().catch(() => undefined);
    }
  };
  await Promise.all(Array.from({ length: Math.min(workers, tasks.length) }, work));
}
