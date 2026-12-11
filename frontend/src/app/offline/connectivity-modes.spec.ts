import { HttpTestingController } from '@angular/common/http/testing';
import { setUpConnectivityService } from '../../testing/connectivity-service-testing';
import {
  ConnectivityService,
  OFFLINE_AFTER_MS,
  PROBE_EVERY_MS,
  PROBE_WHILE_OFFLINE_MS,
} from './connectivity.service';

describe('ConnectivityService modes', () => {
  let service: ConnectivityService;
  let http: HttpTestingController;
  let advance: (milliseconds: number) => void;

  beforeEach(() => {
    ({ service, http, advance } = setUpConnectivityService());
  });

  afterEach(() => {
    jest.useRealTimers();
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

  it('off after on checks the server at once', () => {
    service.applySettings('on', OFFLINE_AFTER_MS);
    service.applySettings('off', OFFLINE_AFTER_MS);
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    expect(service.offline()).toBe(false);
    expect(service.unreachable()).toBe(true);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    http.expectOne('/api/health').flush({ status: 'ok' });
    expect(service.unreachable()).toBe(false);
  });

  it('off keeps probing at the regular interval past the threshold', () => {
    service.applySettings('off', OFFLINE_AFTER_MS);
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    advance(OFFLINE_AFTER_MS);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    expect(http.match('/api/health')).toHaveLength(1);
  });

  it('switching to off with a probe in flight sends no second request', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const inFlight = http.expectOne('/api/health');
    service.applySettings('off', OFFLINE_AFTER_MS);
    expect(http.match('/api/health')).toHaveLength(0);
    inFlight.flush({ status: 'ok' });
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

  it('a probe in flight when switching back to automatic counts as the recheck', () => {
    service.applySettings('off', OFFLINE_AFTER_MS);
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const inFlight = http.expectOne('/api/health');
    service.applySettings('automatic', OFFLINE_AFTER_MS);
    expect(http.match('/api/health')).toHaveLength(0);
    inFlight.error(new ProgressEvent('error'));
    expect(service.unreachable()).toBe(true);
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    http.expectOne('/api/health').error(new ProgressEvent('error'));
    advance(OFFLINE_AFTER_MS - PROBE_EVERY_MS);
    expect(service.offline()).toBe(true);
  });

  it('a late failed probe in on issues no probe afterwards', () => {
    service.noteFailure();
    jest.advanceTimersByTime(PROBE_EVERY_MS);
    const pending = http.expectOne('/api/health');
    service.applySettings('on', OFFLINE_AFTER_MS);
    pending.error(new ProgressEvent('error'));
    jest.advanceTimersByTime(OFFLINE_AFTER_MS * 2);
    expect(http.match('/api/health')).toHaveLength(0);
  });
});
