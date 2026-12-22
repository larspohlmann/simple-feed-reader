import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { SIDEBAR_RELOAD_INTERVAL_MS } from '../state/sidebar-freshness';
import { NotificationCountStore } from './notification-count.store';

describe('NotificationCountStore (#2914)', () => {
  const url = 'https://api.test/api/me/notifications/count';
  let ctrl: HttpTestingController;
  let store: NotificationCountStore;

  const answer = (unseenCount: number) =>
    ctrl.expectOne(url).flush({ networks: [{ network: 'bluesky', unseenCount }] });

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
    store = TestBed.inject(NotificationCountStore);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('asks nothing until it is loaded', () => {
    TestBed.tick();

    ctrl.expectNone(url);
    expect(store.counts()).toEqual(new Map());
  });

  it('loads its count', () => {
    store.load();
    answer(3);

    expect(store.counts()).toEqual(new Map([['bluesky', 3]]));
  });

  it('asks again on a poll tick only once its answer is stale', () => {
    store.load();
    answer(3);

    store.reloadIfStale();
    ctrl.expectNone(url);

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadIfStale();
    answer(2);
    expect(store.counts()).toEqual(new Map([['bluesky', 2]]));
  });

  it('keeps the last count when the read fails', () => {
    store.load();
    answer(3);

    store.load();
    ctrl.expectOne(url).flush(null, { status: 500, statusText: 'Server Error' });

    expect(store.counts()).toEqual(new Map([['bluesky', 3]]));
  });

  it('adopts only the answer to the latest request', () => {
    store.load();
    const stale = ctrl.expectOne(url);
    store.load();

    expect(stale.cancelled).toBe(true);
    answer(3);
    expect(store.counts()).toEqual(new Map([['bluesky', 3]]));
  });

  it('forgets the count at sign-out and drops the answer still on the wire', () => {
    store.load();
    answer(3);
    store.load();
    const inFlight = ctrl.expectOne(url);

    TestBed.inject(TokenStore).clear();
    TestBed.tick();

    expect(inFlight.cancelled).toBe(true);
    expect(store.counts()).toEqual(new Map());
  });

  it('asks at once on a poll tick after the account changed', () => {
    store.load();
    answer(3);

    TestBed.inject(TokenStore).set('user-b.jwt');
    TestBed.tick();
    store.reloadIfStale();

    answer(2);
    expect(store.counts()).toEqual(new Map([['bluesky', 2]]));
  });

  it('keeps the same value when a poll finds nothing changed', () => {
    store.load();
    answer(3);
    const before = store.counts();

    store.load();
    answer(3);

    expect(store.counts()).toBe(before);
  });

  it('names the networks with unseen notifications and totals them', () => {
    store.load();
    answer(3);

    expect(store.unseenNetworks()).toEqual([{ network: 'bluesky', unseenCount: 3 }]);
    expect(store.unseenTotal()).toBe(3);
  });
});
