import { HttpErrorResponse, HttpHeaders, HttpStatusCode } from '@angular/common/http';
import {
  DEFAULT_RETRY_AFTER_MS,
  RateLimitWait,
  parseRetryAfterMs,
  sendWhileRateLimited,
} from './rate-limited';

const tooManyRequests = (retryAfter?: string): HttpErrorResponse =>
  new HttpErrorResponse({
    status: HttpStatusCode.TooManyRequests,
    headers: retryAfter === undefined ? undefined : new HttpHeaders({ 'Retry-After': retryAfter }),
  });

describe('parseRetryAfterMs', () => {
  it('reads Retry-After seconds from a 429', () => {
    expect(parseRetryAfterMs(tooManyRequests('12'))).toBe(12_000);
  });

  it('falls back to the default without a header', () => {
    expect(parseRetryAfterMs(tooManyRequests())).toBe(DEFAULT_RETRY_AFTER_MS);
  });

  it('falls back to the default when the header is not a positive number', () => {
    expect(parseRetryAfterMs(tooManyRequests('abc'))).toBe(DEFAULT_RETRY_AFTER_MS);
    expect(parseRetryAfterMs(tooManyRequests('0'))).toBe(DEFAULT_RETRY_AFTER_MS);
  });

  it('is null for any other error', () => {
    expect(
      parseRetryAfterMs(new HttpErrorResponse({ status: HttpStatusCode.ServiceUnavailable })),
    ).toBeNull();
    expect(parseRetryAfterMs(new Error('boom'))).toBeNull();
  });
});

describe('sendWhileRateLimited', () => {
  const NOW = 1_000_000;
  let interrupted: boolean;
  let waitUntil: jest.Mock<void, [number | null]>;
  let wait: RateLimitWait;

  beforeEach(() => {
    jest.useFakeTimers();
    jest.setSystemTime(NOW);
    interrupted = false;
    waitUntil = jest.fn();
    wait = { isInterrupted: () => interrupted, waitUntil };
  });

  afterEach(() => jest.useRealTimers());

  it('sends once when the first answer is fine', async () => {
    const send = jest.fn().mockResolvedValue('ok');

    await expect(sendWhileRateLimited(send, wait)).resolves.toBe('ok');

    expect(send).toHaveBeenCalledTimes(1);
    expect(waitUntil).not.toHaveBeenCalled();
  });

  it('waits Retry-After, then sends again', async () => {
    const send = jest.fn().mockRejectedValueOnce(tooManyRequests('5')).mockResolvedValueOnce('ok');

    const result = sendWhileRateLimited(send, wait);

    await jest.advanceTimersByTimeAsync(4_999);
    expect(send).toHaveBeenCalledTimes(1);
    expect(waitUntil).toHaveBeenCalledWith(NOW + 5_000);

    await jest.advanceTimersByTimeAsync(1);
    await expect(result).resolves.toBe('ok');
    expect(send).toHaveBeenCalledTimes(2);
    expect(waitUntil).toHaveBeenLastCalledWith(null);
  });

  it('reports the wait once per second so a countdown can follow it', async () => {
    const send = jest.fn().mockRejectedValueOnce(tooManyRequests('3')).mockResolvedValueOnce('ok');

    const result = sendWhileRateLimited(send, wait);
    await jest.advanceTimersByTimeAsync(0);
    expect(waitUntil).toHaveBeenCalledTimes(1);

    await jest.advanceTimersByTimeAsync(1_000);
    expect(waitUntil).toHaveBeenCalledTimes(2);

    await jest.advanceTimersByTimeAsync(2_000);
    await expect(result).resolves.toBe('ok');
    expect(waitUntil.mock.calls).toEqual([[NOW + 3_000], [NOW + 3_000], [NOW + 3_000], [null]]);
  });

  it('keeps waiting through repeated 429s', async () => {
    const send = jest
      .fn()
      .mockRejectedValueOnce(tooManyRequests('1'))
      .mockRejectedValueOnce(tooManyRequests('1'))
      .mockResolvedValueOnce('ok');

    const result = sendWhileRateLimited(send, wait);
    await jest.advanceTimersByTimeAsync(2_000);

    await expect(result).resolves.toBe('ok');
    expect(send).toHaveBeenCalledTimes(3);
  });

  it('ends an overdue wait at once when the clock jumps', async () => {
    const send = jest.fn().mockRejectedValueOnce(tooManyRequests('5')).mockResolvedValueOnce('ok');

    const result = sendWhileRateLimited(send, wait);
    await jest.advanceTimersByTimeAsync(0);
    jest.setSystemTime(NOW + 10 * 60_000);
    await jest.advanceTimersByTimeAsync(1_000);

    await expect(result).resolves.toBe('ok');
    expect(send).toHaveBeenCalledTimes(2);
  });

  it('rethrows when interrupted during the wait', async () => {
    const error = tooManyRequests('60');
    const send = jest.fn().mockRejectedValue(error);
    setTimeout(() => (interrupted = true), 2_000);

    const result = sendWhileRateLimited(send, wait);
    const outcome = expect(result).rejects.toBe(error);
    await jest.advanceTimersByTimeAsync(3_000);

    await outcome;
    expect(send).toHaveBeenCalledTimes(1);
    expect(waitUntil).toHaveBeenLastCalledWith(null);
  });

  it('rethrows any other error at once', async () => {
    const error = new Error('boom');
    const send = jest.fn().mockRejectedValue(error);

    await expect(sendWhileRateLimited(send, wait)).rejects.toBe(error);

    expect(send).toHaveBeenCalledTimes(1);
    expect(waitUntil).not.toHaveBeenCalled();
  });
});
