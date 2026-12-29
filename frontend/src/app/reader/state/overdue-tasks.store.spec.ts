import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { AuthService } from '../../core/auth/auth.service';
import { TokenStore } from '../../core/auth/token.store';
import { OverdueTasksStore } from './overdue-tasks.store';
import { SIDEBAR_RELOAD_INTERVAL_MS } from './sidebar-freshness';

describe('OverdueTasksStore (#3342)', () => {
  const url = 'https://api.test/api/admin/tasks/overdue-count';
  let ctrl: HttpTestingController;
  let store: OverdueTasksStore;
  let isAdmin: boolean;

  const answer = (overdue: number) => ctrl.expectOne(url).flush({ overdue });

  beforeEach(() => {
    jest.useFakeTimers();
    isAdmin = true;
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: { isAdmin: () => isAdmin } },
      ],
    });
    TestBed.inject(TokenStore).set('user-a.jwt');
    ctrl = TestBed.inject(HttpTestingController);
    store = TestBed.inject(OverdueTasksStore);
  });

  afterEach(() => {
    ctrl.verify();
    jest.useRealTimers();
  });

  it('asks nothing for a non-admin', () => {
    isAdmin = false;

    store.reloadIfStale();

    ctrl.expectNone(url);
    expect(store.count()).toBe(0);
  });

  it('loads the count for an admin', () => {
    store.reloadIfStale();
    answer(19);

    expect(store.count()).toBe(19);
  });

  it('asks once the account turns out to be an admin', () => {
    isAdmin = false;
    store.reloadIfStale();
    isAdmin = true;

    store.reloadIfStale();

    answer(19);
  });

  it('asks again only once its answer is stale', () => {
    store.reloadIfStale();
    answer(19);

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS - 1);
    store.reloadIfStale();
    ctrl.expectNone(url);

    jest.advanceTimersByTime(1);
    store.reloadIfStale();
    answer(0);
    expect(store.count()).toBe(0);
  });

  it('keeps the last count when the read fails', () => {
    store.reloadIfStale();
    answer(19);

    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadIfStale();
    ctrl.expectOne(url).flush(null, { status: 500, statusText: 'Server Error' });

    expect(store.count()).toBe(19);
  });

  it('forgets the count at sign-out', () => {
    store.reloadIfStale();
    answer(19);
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.reloadIfStale();
    const inFlight = ctrl.expectOne(url);

    TestBed.inject(TokenStore).clear();
    TestBed.tick();

    expect(inFlight.cancelled).toBe(true);
    expect(store.count()).toBe(0);
  });
});
