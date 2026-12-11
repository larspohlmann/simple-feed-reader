import { HttpErrorResponse, HttpStatusCode } from '@angular/common/http';

export const DEFAULT_RETRY_AFTER_MS = 60_000;

const SLICE_MS = 1000;

export interface RateLimitWait {
  isInterrupted(): boolean;
  waitUntil(time: number | null): void;
}

export const sleep = (ms: number): Promise<void> =>
  new Promise((resolve) => setTimeout(resolve, ms));

export function parseRetryAfterMs(error: unknown): number | null {
  if (!(error instanceof HttpErrorResponse) || error.status !== HttpStatusCode.TooManyRequests) {
    return null;
  }
  const seconds = Number(error.headers.get('Retry-After'));
  return Number.isFinite(seconds) && seconds > 0 ? seconds * 1000 : DEFAULT_RETRY_AFTER_MS;
}

async function waitOut(end: number, wait: RateLimitWait): Promise<void> {
  while (Date.now() < end && !wait.isInterrupted()) {
    wait.waitUntil(end);
    await sleep(Math.min(SLICE_MS, end - Date.now()));
  }
  wait.waitUntil(null);
}

export async function sendWhileRateLimited<T>(
  send: () => Promise<T>,
  wait: RateLimitWait,
): Promise<T> {
  for (;;) {
    try {
      return await send();
    } catch (error) {
      const retryAfterMs = parseRetryAfterMs(error);
      if (retryAfterMs === null) {
        throw error;
      }
      await waitOut(Date.now() + retryAfterMs, wait);
      if (wait.isInterrupted()) {
        throw error;
      }
    }
  }
}
