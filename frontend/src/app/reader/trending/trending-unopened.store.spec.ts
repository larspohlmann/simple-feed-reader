import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { TrendingWindow } from './trending.models';
import { TrendingUnopenedStore } from './trending-unopened.store';
import { TrendingWindowService } from './trending-window.service';

describe('TrendingUnopenedStore (#2913)', () => {
  const url = 'https://api.test/api/trending/unopened';
  let countsAsked: WritableSignal<number>;
  let window: WritableSignal<TrendingWindow>;
  let ctrl: HttpTestingController;
  let store: TrendingUnopenedStore;

  const answer = (window: TrendingWindow, unopened: number) => {
    const request = ctrl.expectOne((each) => each.url === url);
    expect(request.request.params.get('window')).toBe(window);
    request.flush({ window, unopened });
  };

  beforeEach(() => {
    countsAsked = signal(0);
    window = signal<TrendingWindow>('day');
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: SubscriptionsStore, useValue: { countsAsked } },
        { provide: TrendingWindowService, useValue: { window } },
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    ctrl = TestBed.inject(HttpTestingController);
    store = TestBed.inject(TrendingUnopenedStore);
  });

  afterEach(() => ctrl.verify());

  it('asks nothing before the sidebar counts are first asked for', () => {
    TestBed.tick();

    ctrl.expectNone((each) => each.url === url);
    expect(store.unopened()).toEqual({ window: 'day', unopened: 0 });
  });

  it('asks again each time the sidebar counts are asked for', () => {
    countsAsked.set(1);
    TestBed.tick();
    answer('day', 3);
    expect(store.unopened()).toEqual({ window: 'day', unopened: 3 });

    countsAsked.set(2);
    TestBed.tick();
    answer('day', 2);
    expect(store.unopened()).toEqual({ window: 'day', unopened: 2 });
  });

  it('asks for the window the sidebar links to, and again when it changes (D40)', () => {
    countsAsked.set(1);
    TestBed.tick();
    answer('day', 3);

    window.set('week');
    TestBed.tick();
    answer('week', 5);

    expect(store.unopened()).toEqual({ window: 'week', unopened: 5 });
  });

  it('keeps the last count when the Trending read fails, and asks again on the next round', () => {
    countsAsked.set(1);
    TestBed.tick();
    answer('day', 3);

    countsAsked.set(2);
    TestBed.tick();
    ctrl
      .expectOne((each) => each.url === url)
      .flush(null, { status: 500, statusText: 'Server Error' });
    expect(store.unopened()).toEqual({ window: 'day', unopened: 3 });

    countsAsked.set(3);
    TestBed.tick();
    answer('day', 1);
    expect(store.unopened()).toEqual({ window: 'day', unopened: 1 });
  });

  it('adopts only the answer to the latest request', () => {
    countsAsked.set(1);
    TestBed.tick();
    const stale = ctrl.expectOne((each) => each.url === url);
    window.set('week');
    TestBed.tick();

    expect(stale.cancelled).toBe(true);
    answer('week', 5);
    expect(store.unopened()).toEqual({ window: 'week', unopened: 5 });
  });

  it('forgets the count at sign-out and drops the answer still on the wire', () => {
    countsAsked.set(1);
    TestBed.tick();
    answer('day', 3);
    countsAsked.set(2);
    TestBed.tick();
    const inFlight = ctrl.expectOne((each) => each.url === url);

    TestBed.inject(TokenStore).clear();
    TestBed.tick();

    expect(inFlight.cancelled).toBe(true);
    expect(store.unopened()).toEqual({ window: 'day', unopened: 0 });
  });
});
