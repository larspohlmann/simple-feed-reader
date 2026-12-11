import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../core/api';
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

  const failOpenProbes = (): void => {
    for (const request of http.match('/api/health')) {
      request.error(new ProgressEvent('error'));
    }
  };

  const advance = (milliseconds: number): void => {
    for (let elapsed = 0; elapsed < milliseconds; elapsed += 1000) {
      jest.advanceTimersByTime(1000);
      failOpenProbes();
    }
  };

  beforeEach(() => {
    jest.useFakeTimers();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    service = TestBed.inject(ConnectivityService);
    http = TestBed.inject(HttpTestingController);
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

  it('probes without a token', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const probe = http.expectOne('/api/health');
    expect(probe.request.headers.has('Authorization')).toBe(false);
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
  it('on goes offline at once and never probes', () => {
    service.applySettings('on', OFFLINE_AFTER_MS);
    expect(service.mode()).toBe('on');
    expect(service.offline()).toBe(true);
    expect(service.unreachable()).toBe(true);
    window.dispatchEvent(new Event('online'));
    jest.advanceTimersByTime(OFFLINE_AFTER_MS);
    expect(http.match('/api/health')).toHaveLength(0);
  });

  it('on ignores successes and failures', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const pending = http.expectOne('/api/health');
    service.applySettings('on', OFFLINE_AFTER_MS);
    pending.error(new ProgressEvent('error'));
    service.noteSuccess();
    service.noteFailure();
    service.goOffline();
    jest.advanceTimersByTime(OFFLINE_AFTER_MS);
    expect(service.offline()).toBe(true);
    expect(service.unreachable()).toBe(true);
    expect(http.match('/api/health')).toHaveLength(0);
  });

  it('off clears offline at once', () => {
    service.goOffline();
    service.applySettings('off', OFFLINE_AFTER_MS);
    expect(service.mode()).toBe('off');
    expect(service.offline()).toBe(false);
  });

  it('off never goes offline but still tracks unreachable', () => {
    service.applySettings('off', OFFLINE_AFTER_MS);
    service.goOffline();
    expect(service.offline()).toBe(false);
    service.noteFailure();
    advance(OFFLINE_AFTER_MS * 2);
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(true);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    http.expectOne('/api/health').flush({ status: 'ok' });
    expect(service.unreachable()).toBe(false);
  });

  it('off after on keeps probing until the server answers', () => {
    service.applySettings('on', OFFLINE_AFTER_MS);
    service.applySettings('off', OFFLINE_AFTER_MS);
    expect(service.unreachable()).toBe(true);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    http.expectOne('/api/health').flush({ status: 'ok' });
    expect(service.unreachable()).toBe(false);
  });

  it('back to automatic probes at once and waits a fresh threshold', () => {
    service.applySettings('on', OFFLINE_AFTER_MS);
    service.applySettings('automatic', OFFLINE_AFTER_MS);
    expect(service.mode()).toBe('automatic');
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(false);
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    expect(service.unreachable()).toBe(true);
    advance(OFFLINE_AFTER_MS - 1000);
    expect(service.offline()).toBe(false);
    advance(1000);
    expect(service.offline()).toBe(true);
  });

  it('back to automatic goes online when the server answers', () => {
    service.applySettings('on', OFFLINE_AFTER_MS);
    service.applySettings('automatic', OFFLINE_AFTER_MS);
    http.expectOne('/api/health').flush({ status: 'ok' });
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(false);
  });

  it('uses the applied threshold', () => {
    service.applySettings('automatic', 15_000);
    service.noteFailure();
    advance(14_000);
    expect(service.offline()).toBe(false);
    advance(1000);
    expect(service.offline()).toBe(true);
  });

  it('a new threshold does not restart a running offline timer', () => {
    service.noteFailure();
    advance(10_000);
    service.applySettings('automatic', 15_000);
    advance(OFFLINE_AFTER_MS - 10_000 - 1000);
    expect(service.offline()).toBe(false);
    expect(http.match('/api/health')).toHaveLength(0);
    advance(1000);
    expect(service.offline()).toBe(true);
  });

  it('checkNow answers without changing state', async () => {
    service.applySettings('on', OFFLINE_AFTER_MS);
    const answer = service.checkNow();
    http.expectOne('/api/health').flush({ status: 'ok' });
    await expect(answer).resolves.toBe(true);
    expect(service.offline()).toBe(true);
    expect(service.unreachable()).toBe(true);
  });

  it('checkNow counts an error status as an answer and a network error as none', async () => {
    const errorStatus = service.checkNow();
    http.expectOne('/api/health').flush('', { status: 503, statusText: 'Unavailable' });
    await expect(errorStatus).resolves.toBe(true);
    const networkError = service.checkNow();
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    await expect(networkError).resolves.toBe(false);
    expect(service.unreachable()).toBe(false);
  });

  it('checkNow leaves the regular probe running', () => {
    service.noteFailure();
    void service.checkNow();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    expect(http.match('/api/health')).toHaveLength(2);
  });

  it('goOnline leaves offline at once', () => {
    service.goOffline();
    service.goOnline();
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(false);
    jest.advanceTimersByTime(PROBE_WHILE_OFFLINE_MS);
    expect(http.match('/api/health')).toHaveLength(0);
  });
});
