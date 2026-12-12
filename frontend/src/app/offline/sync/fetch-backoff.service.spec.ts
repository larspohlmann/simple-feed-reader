import { HttpErrorResponse, HttpHeaders, HttpStatusCode } from '@angular/common/http';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { AccountIdentity } from '../../core/auth/account-identity';
import { FetchBackoff, FIRST_WAIT_MS, LONGEST_WAIT_MS } from './fetch-backoff.service';

const KEY = 'image https://img.test/a.jpg';
const HOUR = 60 * 60_000;

function httpError(status: number): HttpErrorResponse {
  return new HttpErrorResponse({ status, headers: new HttpHeaders() });
}

describe('FetchBackoff', () => {
  let backoff: FetchBackoff;
  let userId: ReturnType<typeof signal<number | null>>;
  let now: number;

  function mount(): FetchBackoff {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [{ provide: AccountIdentity, useValue: { userId } }],
    });
    return TestBed.inject(FetchBackoff);
  }

  beforeEach(() => {
    localStorage.clear();
    now = Date.UTC(2026, 11, 12);
    jest.spyOn(Date, 'now').mockImplementation(() => now);
    userId = signal<number | null>(1);
    backoff = mount();
  });

  afterEach(() => jest.restoreAllMocks());

  it('lets an address through that never failed', () => {
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('waits an hour after a refusal, then lets it through again', () => {
    backoff.noteFailure(KEY, httpError(HttpStatusCode.Forbidden));

    now += FIRST_WAIT_MS - 1;
    expect(backoff.isWaiting(KEY)).toBe(true);
    now += 1;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('doubles the wait with every further failure', () => {
    for (const wait of [HOUR, 2 * HOUR, 4 * HOUR]) {
      backoff.noteFailure(KEY, httpError(HttpStatusCode.BadGateway));
      now += wait - 1;
      expect(backoff.isWaiting(KEY)).toBe(true);
      now += 1;
      expect(backoff.isWaiting(KEY)).toBe(false);
    }
  });

  it('never waits longer than seven days', () => {
    for (let failure = 0; failure < 20; failure++) backoff.noteFailure(KEY, new Error('timeout'));

    now += LONGEST_WAIT_MS;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('waits seven days after a 404', () => {
    backoff.noteFailure(KEY, httpError(HttpStatusCode.NotFound));

    now += LONGEST_WAIT_MS - 1;
    expect(backoff.isWaiting(KEY)).toBe(true);
    now += 1;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('starts an hour after an extraction the server could not make', () => {
    backoff.noteUnextractable(KEY);

    now += FIRST_WAIT_MS - 1;
    expect(backoff.isWaiting(KEY)).toBe(true);
  });

  it.each([
    ['a lost connection', 0],
    ['a rate limit', HttpStatusCode.TooManyRequests],
  ])('does not hold %s against the address', (_, status) => {
    backoff.noteFailure(KEY, httpError(status));

    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('forgets the failures after a success', () => {
    backoff.noteFailure(KEY, httpError(HttpStatusCode.BadGateway));
    backoff.noteFailure(KEY, httpError(HttpStatusCode.BadGateway));
    backoff.noteSuccess(KEY);
    expect(backoff.isWaiting(KEY)).toBe(false);

    backoff.noteFailure(KEY, httpError(HttpStatusCode.BadGateway));
    now += FIRST_WAIT_MS;
    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('keeps waiting after the app restarts', () => {
    backoff.noteFailure(KEY, httpError(HttpStatusCode.Forbidden));

    expect(mount().isWaiting(KEY)).toBe(true);
  });

  it('keeps each account to itself', () => {
    backoff.noteFailure(KEY, httpError(HttpStatusCode.Forbidden));
    userId.set(2);

    expect(backoff.isWaiting(KEY)).toBe(false);
  });

  it('drops an address a week after its wait ended', () => {
    backoff.noteFailure(KEY, httpError(HttpStatusCode.Forbidden));
    now += FIRST_WAIT_MS + LONGEST_WAIT_MS;
    backoff.noteFailure('image https://img.test/b.jpg', httpError(HttpStatusCode.Forbidden));

    expect(localStorage.getItem('sfr.user.1.offlineFetchBackoff')).not.toContain('a.jpg');
  });

  it('starts over from a stored value it cannot read', () => {
    localStorage.setItem('sfr.user.1.offlineFetchBackoff', '{not json');

    expect(backoff.isWaiting(KEY)).toBe(false);
    backoff.noteFailure(KEY, httpError(HttpStatusCode.Forbidden));
    expect(backoff.isWaiting(KEY)).toBe(true);
  });
});
