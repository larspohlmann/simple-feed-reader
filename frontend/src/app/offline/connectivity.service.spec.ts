import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../core/api';
import { ConnectivityService, OFFLINE_AFTER_MS, PROBE_EVERY_MS } from './connectivity.service';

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

  it('counts a probe that never answers as a failure', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    http.expectOne('/api/health');
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    expect(service.unreachable()).toBe(true);
    http.expectOne('/api/health');
  });
});
