import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../core/api';
import { setUpConnectivityService } from '../../testing/connectivity-service-testing';
import {
  ConnectivityService,
  OFFLINE_AFTER_MS,
  PROBE_EVERY_MS,
  PROBE_TIMEOUT_MS,
  PROBE_WHILE_OFFLINE_MS,
} from './connectivity.service';

describe('ConnectivityService', () => {
  let service: ConnectivityService;
  let http: HttpTestingController;
  let advance: (milliseconds: number) => void;

  beforeEach(() => {
    ({ service, http, advance } = setUpConnectivityService());
  });

  afterEach(() => {
    jest.useRealTimers();
  });

  it('a dropout under a minute changes nothing', () => {
    service.noteFailure();
    expect(service.unreachable()).toBe(true);
    advance(OFFLINE_AFTER_MS - 1000);
    expect(service.offline()).toBe(false);
    service.noteSuccess();
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(false);
    jest.advanceTimersByTime(OFFLINE_AFTER_MS);
    expect(service.offline()).toBe(false);
  });

  it('goes offline after a minute without a success', () => {
    service.noteFailure();
    advance(OFFLINE_AFTER_MS);
    expect(service.offline()).toBe(true);
    expect(service.unreachable()).toBe(true);
  });

  it('the first success switches back at once', () => {
    service.noteFailure();
    advance(OFFLINE_AFTER_MS);
    expect(service.offline()).toBe(true);

    jest.advanceTimersByTime(10_000);
    http.expectOne('/api/health').flush({ status: 'ok' });

    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(false);
  });

  it('navigator offline starts the check, not the switch', () => {
    window.dispatchEvent(new Event('offline'));
    expect(service.unreachable()).toBe(true);
    expect(service.offline()).toBe(false);
  });

  it('the online event probes at once', () => {
    service.noteFailure();
    window.dispatchEvent(new Event('online'));
    http.expectOne('/api/health').flush({ status: 'ok' });
    expect(service.unreachable()).toBe(false);
  });

  it('probes without a token, past the service worker', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const probe = http.expectOne('/api/health');
    expect(probe.request.headers.has('Authorization')).toBe(false);
    expect(probe.request.headers.has('ngsw-bypass')).toBe(true);
    probe.flush({});
  });

  it('cancels a probe that never answers and issues the next one at the interval', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const first = http.expectOne('/api/health');
    jest.advanceTimersByTime(PROBE_TIMEOUT_MS);
    expect(first.cancelled).toBe(true);
    expect(service.unreachable()).toBe(true);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const second = http.expectOne('/api/health');
    expect(second).not.toBe(first);
    expect(second.cancelled).toBe(false);
  });

  it('goes offline when probes only ever time out', () => {
    service.noteFailure();
    for (let elapsed = 0; elapsed < OFFLINE_AFTER_MS; elapsed += 1000) {
      jest.advanceTimersByTime(1000);
    }
    expect(service.offline()).toBe(true);
  });

  it('keeps one probe outstanding per interval after a success then a failure', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const stale = http.expectOne('/api/health');
    service.noteSuccess();
    service.noteFailure();
    stale.error(new ProgressEvent('error'));
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    expect(http.match('/api/health')).toHaveLength(1);
  });

  it('goes offline by hand at once and probes at the offline interval', () => {
    service.goOffline();
    expect(service.offline()).toBe(true);
    expect(service.unreachable()).toBe(true);

    jest.advanceTimersByTime(PROBE_EVERY_MS);
    expect(http.match('/api/health')).toHaveLength(0);
    jest.advanceTimersByTime(PROBE_WHILE_OFFLINE_MS - PROBE_EVERY_MS);
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    expect(service.offline()).toBe(true);

    jest.advanceTimersByTime(PROBE_WHILE_OFFLINE_MS);
    http.expectOne('/api/health').flush({ status: 'ok' });
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(false);
  });

  it('going offline by hand during a dropout keeps one probe at the offline interval', () => {
    service.noteFailure();
    service.goOffline();
    jest.advanceTimersByTime(PROBE_WHILE_OFFLINE_MS);
    expect(http.match('/api/health')).toHaveLength(1);
  });

  it('a failed probe sent before a success is ignored', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const stale = http.expectOne('/api/health');
    service.noteSuccess();
    stale.error(new ProgressEvent('error'));
    expect(service.unreachable()).toBe(false);
    jest.advanceTimersByTime(PROBE_WHILE_OFFLINE_MS);
    expect(http.match('/api/health')).toHaveLength(0);
  });

  describe('confirming the server answers', () => {
    it('asks nothing while the link is up', async () => {
      await expect(service.confirmReachable()).resolves.toBe(true);
      http.expectNone('/api/health');
    });

    it('asks the server after a dropped request and goes back up when it answers', async () => {
      service.applySettings('off', OFFLINE_AFTER_MS);
      http.expectOne('/api/health').flush({});
      service.noteFailure();

      const confirmed = service.confirmReachable();
      http.expectOne('/api/health').flush({ status: 'ok' });

      await expect(confirmed).resolves.toBe(true);
      expect(service.unreachable()).toBe(false);
    });

    it('stays unreachable when the server does not answer', async () => {
      service.noteFailure();

      const confirmed = service.confirmReachable();
      http.expectOne('/api/health').error(new ProgressEvent('error'));

      await expect(confirmed).resolves.toBe(false);
      expect(service.unreachable()).toBe(true);
    });

    it('asks nothing in on', async () => {
      service.applySettings('on', OFFLINE_AFTER_MS);

      await expect(service.confirmReachable()).resolves.toBe(false);
      http.expectNone('/api/health');
    });
  });
});

describe('ConnectivityService before settings apply', () => {
  it('starts in off before settings apply', () => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    const service = TestBed.inject(ConnectivityService);
    expect(service.mode()).toBe('off');
    expect(service.offline()).toBe(false);
  });
});
