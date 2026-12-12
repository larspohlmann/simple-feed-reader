import { HttpErrorResponse, HttpHeaders, HttpStatusCode } from '@angular/common/http';
import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { userDeviceKey } from '../../core/preferences/user-device-storage';
import {
  FETCH_BACKOFF_NAME,
  FIRST_WAIT_MS,
  FetchBackoff,
  LONGEST_WAIT_MS,
} from './fetch-backoff.service';

const KEY = 'image https://img.test/a.jpg';
const STORED_KEY = userDeviceKey(1, FETCH_BACKOFF_NAME);

function httpError(status: number): HttpErrorResponse {
  return new HttpErrorResponse({ status, headers: new HttpHeaders() });
}

describe('FetchBackoff', () => {
  let backoff: FetchBackoff;
  let userId: WritableSignal<number | null>;
  let now: number;

  function mount(): FetchBackoff {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ providers: [provideAccountIdentity(userId)] });
    return TestBed.inject(FetchBackoff);
  }

  function fail(error: unknown, key = KEY): Promise<unknown> {
    return backoff.attempt(key, () => Promise.reject(error));
  }

  beforeEach(() => {
    localStorage.clear();
    now = Date.UTC(2026, 11, 12);
    jest.spyOn(Date, 'now').mockImplementation(() => now);
    userId = signal<number | null>(1);
    backoff = mount();
  });

  afterEach(() => jest.restoreAllMocks());

  it('hands back what the request answered', async () => {
    await expect(backoff.attempt(KEY, () => Promise.resolve('bytes'))).resolves.toBe('bytes');
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('hands back null for a failure, and waits an hour', async () => {
    await expect(fail(httpError(HttpStatusCode.Forbidden))).resolves.toBeNull();

    now += FIRST_WAIT_MS - 1;
    expect(backoff.isWaiting(KEY)).toBe(true);
    now += 1;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('doubles the wait with every further failure', async () => {
    for (const wait of [FIRST_WAIT_MS, 2 * FIRST_WAIT_MS, 4 * FIRST_WAIT_MS]) {
      await fail(httpError(HttpStatusCode.BadGateway));
      now += wait - 1;
      expect(backoff.isWaiting(KEY)).toBe(true);
      now += 1;
      expect(backoff.isWaiting(KEY)).toBe(false);
    }
  });

  it('counts an error that is not an HTTP answer, such as a page the server could not extract', async () => {
    await fail(new Error('unextractable'));

    now += FIRST_WAIT_MS - 1;
    expect(backoff.isWaiting(KEY)).toBe(true);
  });

  it('never waits longer than seven days', async () => {
    for (let failure = 0; failure < 20; failure++) await fail(new Error('timeout'));

    now += LONGEST_WAIT_MS;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('waits seven days after a 404', async () => {
    await fail(httpError(HttpStatusCode.NotFound));

    now += LONGEST_WAIT_MS - 1;
    expect(backoff.isWaiting(KEY)).toBe(true);
    now += 1;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it.each([
    ['a lost connection', 0],
    ['a rate limit', HttpStatusCode.TooManyRequests],
  ])('does not hold %s against the address', async (_, status) => {
    await fail(httpError(status));

    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('forgets the failures after a success', async () => {
    await fail(httpError(HttpStatusCode.BadGateway));
    await fail(httpError(HttpStatusCode.BadGateway));
    await backoff.attempt(KEY, () => Promise.resolve('bytes'));
    expect(backoff.isWaiting(KEY)).toBe(false);

    await fail(httpError(HttpStatusCode.BadGateway));
    now += FIRST_WAIT_MS;
    expect(backoff.isWaiting(KEY)).toBe(false);
    expect(localStorage.getItem(STORED_KEY)).not.toBeNull();
  });

  it('leaves nothing stored once every address succeeded', async () => {
    await fail(httpError(HttpStatusCode.BadGateway));
    await backoff.attempt(KEY, () => Promise.resolve('bytes'));

    expect(localStorage.getItem(STORED_KEY)).toBeNull();
  });

  it('keeps waiting after the app restarts', async () => {
    await fail(httpError(HttpStatusCode.Forbidden));

    expect(mount().isWaiting(KEY)).toBe(true);
  });

  it('keeps each account to itself', async () => {
    await fail(httpError(HttpStatusCode.Forbidden));
    userId.set(2);

    expect(backoff.isWaiting(KEY)).toBe(false);
    userId.set(1);
    expect(backoff.isWaiting(KEY)).toBe(true);
  });

  it('drops an address a week after its wait ended', async () => {
    await fail(httpError(HttpStatusCode.Forbidden));
    now += FIRST_WAIT_MS + LONGEST_WAIT_MS;
    await fail(httpError(HttpStatusCode.Forbidden), 'image https://img.test/b.jpg');

    expect(localStorage.getItem(STORED_KEY)).not.toContain('a.jpg');
  });

  it('starts over from a stored value it cannot read', async () => {
    localStorage.setItem(STORED_KEY, '{not json');
    backoff = mount();

    expect(backoff.isWaiting(KEY)).toBe(false);
    await fail(httpError(HttpStatusCode.Forbidden));
    expect(backoff.isWaiting(KEY)).toBe(true);
  });
});
