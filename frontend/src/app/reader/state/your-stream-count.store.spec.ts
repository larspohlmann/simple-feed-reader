import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { NO_YOUR_STREAM_TALLY } from './your-stream-tally';
import { SIDEBAR_RELOAD_INTERVAL_MS } from './sidebar-freshness';
import { YourStreamCountStore } from './your-stream-count.store';

describe('YourStreamCountStore (#2914)', () => {
  const url = 'https://api.test/api/entries/your-stream/count';
  let ctrl: HttpTestingController;
  let store: YourStreamCountStore;

  const answer = (unreadCount: number) =>
    ctrl.expectOne(url).flush({ available: true, unreadCount, entryCount: 9 });

  beforeEach(() => {
    jest.useFakeTimers();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    ctrl = TestBed.inject(HttpTestingController);
    store = TestBed.inject(YourStreamCountStore);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('asks nothing until it is loaded', () => {
    TestBed.tick();

    ctrl.expectNone(url);
    expect(store.tally()).toEqual(NO_YOUR_STREAM_TALLY);
  });

  it('loads its count', () => {
    store.load();
    answer(3);

    expect(store.tally()).toEqual({ available: true, unreadCount: 3, entryCount: 9 });
  });

  it('asks again on a poll tick only once its answer is stale', () => {
    store.load();
    answer(3);

    store.reloadIfStale();
    ctrl.expectNone(url);

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadIfStale();
    answer(2);
    expect(store.tally()).toEqual({ available: true, unreadCount: 2, entryCount: 9 });
  });

  it('keeps the last count when the read fails', () => {
    store.load();
    answer(3);

    store.load();
    ctrl.expectOne(url).flush(null, { status: 500, statusText: 'Server Error' });

    expect(store.tally()).toEqual({ available: true, unreadCount: 3, entryCount: 9 });
  });

  it('adopts only the answer to the latest request', () => {
    store.load();
    const stale = ctrl.expectOne(url);
    store.load();

    expect(stale.cancelled).toBe(true);
    answer(3);
    expect(store.tally()).toEqual({ available: true, unreadCount: 3, entryCount: 9 });
  });

  it('forgets the count at sign-out and drops the answer still on the wire', () => {
    store.load();
    answer(3);
    store.load();
    const inFlight = ctrl.expectOne(url);

    TestBed.inject(TokenStore).clear();
    TestBed.tick();

    expect(inFlight.cancelled).toBe(true);
    expect(store.tally()).toEqual(NO_YOUR_STREAM_TALLY);
  });

  it('asks at once on a poll tick after the account changed', () => {
    store.load();
    answer(3);

    TestBed.inject(TokenStore).set('user-b.jwt');
    TestBed.tick();
    store.reloadIfStale();

    answer(2);
    expect(store.tally()).toEqual({ available: true, unreadCount: 2, entryCount: 9 });
  });

  it('drops to zero when its list is marked read, and discards the answer still on the wire', () => {
    store.load();
    answer(3);
    store.load();
    const overtaken = ctrl.expectOne(url);

    store.markListRead();

    expect(overtaken.cancelled).toBe(true);
    expect(store.tally()).toEqual({ available: true, unreadCount: 0, entryCount: 9 });
    store.reloadIfStale();
    ctrl.expectNone(url);
  });

  it('keeps the same value when a poll finds nothing changed', () => {
    store.load();
    answer(3);
    const before = store.tally();

    store.load();
    answer(3);

    expect(store.tally()).toBe(before);
  });
});
