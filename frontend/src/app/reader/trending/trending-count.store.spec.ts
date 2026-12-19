import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { SIDEBAR_RELOAD_INTERVAL_MS } from '../state/sidebar-freshness';
import { TrendingCountStore } from './trending-count.store';

describe('TrendingCountStore (#3075)', () => {
  const url = 'https://api.test/api/trending/count';
  const toBadge = (each: { url: string }) => each.url === url;
  let trendingEnabled: WritableSignal<boolean>;
  let ctrl: HttpTestingController;
  let store: TrendingCountStore;

  const answer = (stories: number) => {
    const request = ctrl.expectOne(toBadge);
    expect(request.request.params.keys()).toEqual([]);
    request.flush({ stories });
  };

  beforeEach(() => {
    jest.useFakeTimers();
    trendingEnabled = signal(true);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: PreferencesService, useValue: { trendingEnabled } },
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    ctrl = TestBed.inject(HttpTestingController);
    store = TestBed.inject(TrendingCountStore);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('asks nothing until it is loaded', () => {
    TestBed.tick();

    ctrl.expectNone(toBadge);
    expect(store.stories()).toBe(0);
  });

  it('loads the stories of the 24h tab', () => {
    store.load();
    answer(3);

    expect(store.stories()).toBe(3);
  });

  it('asks again on a poll tick only once its answer is stale', () => {
    store.load();
    answer(3);

    store.reloadIfStale();
    ctrl.expectNone(toBadge);

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadIfStale();
    answer(2);
    expect(store.stories()).toBe(2);
  });


  it('keeps the last count when the read fails', () => {
    store.load();
    answer(3);

    store.load();
    ctrl.expectOne(toBadge).flush(null, { status: 500, statusText: 'Server Error' });

    expect(store.stories()).toBe(3);
  });

  it('adopts only the answer to the latest request', () => {
    store.load();
    const stale = ctrl.expectOne(toBadge);
    store.load();

    expect(stale.cancelled).toBe(true);
    answer(4);
    expect(store.stories()).toBe(4);
  });

  it('forgets the count at sign-out and drops the answer still on the wire', () => {
    store.load();
    answer(3);
    store.load();
    const inFlight = ctrl.expectOne(toBadge);

    TestBed.inject(TokenStore).clear();
    TestBed.tick();

    expect(inFlight.cancelled).toBe(true);
    expect(store.stories()).toBe(0);
  });

  it('asks nothing while the reader has Trending switched off', () => {
    trendingEnabled.set(false);
    TestBed.tick();

    store.load();
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadIfStale();

    ctrl.expectNone(toBadge);
    expect(store.stories()).toBe(0);
  });

  it('loads once the reader switches Trending on', () => {
    trendingEnabled.set(false);
    TestBed.tick();

    trendingEnabled.set(true);
    TestBed.tick();

    answer(3);
    expect(store.stories()).toBe(3);
  });

  it('drops the count and the answer on the wire once the reader switches Trending off', () => {
    store.load();
    answer(3);
    store.load();
    const inFlight = ctrl.expectOne(toBadge);

    trendingEnabled.set(false);
    TestBed.tick();

    expect(inFlight.cancelled).toBe(true);
    expect(store.stories()).toBe(0);
  });

  it('asks nothing at construction for a preference already on', () => {
    TestBed.tick();

    ctrl.expectNone(toBadge);
  });

});
