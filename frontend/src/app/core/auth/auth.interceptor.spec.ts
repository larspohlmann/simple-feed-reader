import { TestBed } from '@angular/core/testing';
import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { NavigationEnd, Router } from '@angular/router';
import { Subject } from 'rxjs';
import { API_BASE_URL } from '../api';
import { ConnectivityService } from '../../offline/connectivity.service';
import { ClientErrorReporter } from '../errors/client-error-reporter';
import { httpMethodOf } from '../errors/client-error-http-method';
import { TokenStore } from './token.store';
import { authInterceptor } from './auth.interceptor';
import {
  retryingTransientGatewayErrors,
  transientGatewayRetryInterceptor,
} from '../http/retry-transient-gateway-errors';
import { CatalogStore } from '../../reader/feeds/catalog/catalog.store';
import { AiAvailabilityService } from '../ai-availability.service';
import { AuthService, CurrentUser } from './auth.service';
import { ReaderLocationService } from './reader-location.service';
import { jwtWith } from '../../../testing/jwt-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';

describe('authInterceptor', () => {
  let http: HttpClient;
  let ctrl: HttpTestingController;
  let tokens: TokenStore;
  let events: Subject<unknown>;
  let reportSpy: jest.Mock;
  const navigate = jest.fn();

  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    events = new Subject<unknown>();
    reportSpy = jest.fn();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(withInterceptors([authInterceptor])),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: Router, useValue: { events, navigate } },
        { provide: ClientErrorReporter, useValue: { report: reportSpy } },
      ],
    });
    http = TestBed.inject(HttpClient);
    ctrl = TestBed.inject(HttpTestingController);
    tokens = TestBed.inject(TokenStore);
  });
  afterEach(() => ctrl.verify());

  it('attaches the bearer header to API requests when a token exists', () => {
    tokens.set('jwt-abc');
    http.get('https://api.test/api/me').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/me');
    expect(testRequest.request.headers.get('Authorization')).toBe('Bearer jwt-abc');
    testRequest.flush({});
  });

  it('does not attach a header when there is no token', () => {
    http.get('https://api.test/api/me').subscribe();
    const testRequest = ctrl.expectOne('https://api.test/api/me');
    expect(testRequest.request.headers.has('Authorization')).toBe(false);
    testRequest.flush({});
  });

  it('clears the token and routes to /login on 401', () => {
    tokens.set('jwt-abc');
    http.get('https://api.test/api/me').subscribe({ error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/me')
      .flush(null, { status: 401, statusText: 'Unauthorized' });
    expect(tokens.token()).toBeNull();
    expect(navigate).toHaveBeenCalledWith(['/login']);
  });

  it.each([
    ['the same account', 1, '/?tag=17&entry=42-example#comments'],
    ['another account', 2, '/'],
  ])('after a 401, %s signs in at its own destination', (_, signsInNext, destination) => {
    const location = TestBed.inject(ReaderLocationService);
    tokens.set(jwtWith({ userId: 1 }));
    events.next(new NavigationEnd(1, '/?tag=17', '/?tag=17&entry=42-example#comments'));

    http.get('https://api.test/api/me').subscribe({ error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/me')
      .flush(null, { status: 401, statusText: 'Unauthorized' });

    tokens.set(jwtWith({ userId: signsInNext }));
    expect(location.consumeSignInReturnUrl()).toBe(destination);
  });

  it('does not restore the prior account destination after logout then failed password sign-in', () => {
    const auth = TestBed.inject(AuthService);
    const location = TestBed.inject(ReaderLocationService);
    tokens.set('account-a');
    location.rememberAttemptedReaderUrl('/?tag=17&entry=42-account-a#comments');

    auth.logout();
    auth.login('account-b@example.test', 'wrong-password').subscribe({ error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/auth/login')
      .flush(null, { status: 401, statusText: 'Unauthorized' });

    expect(location.consumeSignInReturnUrl()).toBe('/');
  });

  it('does not restore an expired-session destination after explicit logout', () => {
    const auth = TestBed.inject(AuthService);
    const location = TestBed.inject(ReaderLocationService);
    tokens.set('account-a');
    location.rememberAttemptedReaderUrl('/?tag=17&entry=42-account-a#comments');

    http.get('https://api.test/api/me').subscribe({ error: () => undefined });
    const request = ctrl.expectOne('https://api.test/api/me');
    auth.logout();
    request.flush(null, { status: 401, statusText: 'Unauthorized' });

    expect(location.consumeSignInReturnUrl()).toBe('/');
  });

  it('does not save a return destination for a 401 request that carried no token', () => {
    const location = TestBed.inject(ReaderLocationService);
    tokens.set('account-a');
    location.rememberAttemptedReaderUrl('/?tag=17&entry=42-account-a#comments');
    location.clearSignInReturnUrl();

    http.get('https://public.example.test/denied').subscribe({ error: () => undefined });
    const request = ctrl.expectOne('https://public.example.test/denied');
    expect(request.request.headers.has('Authorization')).toBe(false);
    request.flush(null, { status: 401, statusText: 'Unauthorized' });

    expect(location.consumeSignInReturnUrl()).toBe('/');
  });

  // This path never calls AuthService.logout(), so a per-user cache that reset
  // itself there alone would survive an expired session into the next one
  // (#263). The token is the trigger, so this path is covered too.
  it('voids per-user caches on 401, the same as an explicit logout', () => {
    tokens.set('jwt-abc');
    const catalog = TestBed.inject(CatalogStore);
    catalog.load();
    ctrl.expectOne('https://api.test/api/catalog').flush({ categories: [] });
    expect(catalog.resolved()).toBe(true);

    http.get('https://api.test/api/me').subscribe({ error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/me')
      .flush(null, { status: 401, statusText: 'Unauthorized' });
    TestBed.tick();

    expect(catalog.resolved()).toBe(false);
  });

  // Same hole, second cache: an expired session that never reaches logout()
  // would otherwise offer the next account AI on the previous account's model,
  // and keep offering it if that account's own /api/me never resolves (#263).
  it('drops AI availability on 401, so an expired session cannot hand it on', () => {
    tokens.set('jwt-abc');
    const ai = TestBed.inject(AiAvailabilityService);
    ai.adopt({ ai: { ready: true, model: 'gpt-4o' } } as CurrentUser);
    expect(ai.ready()).toBe(true);

    http.get('https://api.test/api/me').subscribe({ error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/me')
      .flush(null, { status: 401, statusText: 'Unauthorized' });
    TestBed.tick();

    expect(ai.ready()).toBe(false);
    expect(ai.model()).toBeNull();
  });

  it('reports a 500 failure with the HttpErrorResponse itself, its method remembered', () => {
    http
      .get('https://api.test/api/entries?q=secret')
      .subscribe({ next: () => undefined, error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/entries?q=secret')
      .flush('boom', { status: 500, statusText: 'Server Error' });

    expect(reportSpy).toHaveBeenCalledTimes(1);
    const [reported] = reportSpy.mock.calls[0];
    expect(reported.status).toBe(500);
    expect(httpMethodOf(reported)).toBe('GET');
    expect(reported.url).toContain('q=secret');
  });

  it('reports a network failure (status 0)', () => {
    http
      .get('https://api.test/api/entries')
      .subscribe({ next: () => undefined, error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/entries')
      .error(new ProgressEvent('error'), { status: 0, statusText: '' });

    expect(reportSpy).toHaveBeenCalledTimes(1);
    expect(reportSpy.mock.calls[0][0].status).toBe(0);
  });

  it('does not report a status-0 failure during a known outage', () => {
    TestBed.inject(ConnectivityService).noteFailure();
    http
      .get('https://api.test/api/entries')
      .subscribe({ next: () => undefined, error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/entries')
      .error(new ProgressEvent('error'), { status: 0, statusText: '' });

    expect(reportSpy).not.toHaveBeenCalled();
  });

  it('does not report a 401', () => {
    http
      .get('https://api.test/api/entries')
      .subscribe({ next: () => undefined, error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/entries')
      .flush('no', { status: 401, statusText: 'Unauthorized' });

    expect(reportSpy).not.toHaveBeenCalled();
  });

  it('does not report a failure of the client-errors endpoint itself', () => {
    http
      .post('https://api.test/api/client-errors', {})
      .subscribe({ next: () => undefined, error: () => undefined });
    ctrl
      .expectOne('https://api.test/api/client-errors')
      .flush('boom', { status: 500, statusText: 'Server Error' });

    expect(reportSpy).not.toHaveBeenCalled();
  });

  describe('behind the transient gateway retry (#1420)', () => {
    let retryingHttp: HttpClient;
    let retryingCtrl: HttpTestingController;

    beforeEach(() => {
      jest.useFakeTimers();
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [provideTranslocoTesting()],
        providers: [
          provideHttpClient(withInterceptors([authInterceptor, transientGatewayRetryInterceptor])),
          provideHttpClientTesting(),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          { provide: Router, useValue: { events, navigate } },
          { provide: ClientErrorReporter, useValue: { report: reportSpy } },
        ],
      });
      retryingHttp = TestBed.inject(HttpClient);
      retryingCtrl = TestBed.inject(HttpTestingController);
      ctrl = retryingCtrl;
    });
    afterEach(() => jest.useRealTimers());

    const getRetrying = (): void => {
      retryingHttp
        .get('https://api.test/api/entries', { context: retryingTransientGatewayErrors() })
        .subscribe({ error: () => undefined });
    };
    const failWith504 = (): void =>
      retryingCtrl
        .expectOne('https://api.test/api/entries')
        .flush(null, { status: 504, statusText: 'Gateway Timeout' });

    it('reports nothing when a retry recovers the read', () => {
      getRetrying();
      failWith504();
      jest.advanceTimersByTime(2000);
      retryingCtrl.expectOne('https://api.test/api/entries').flush({});

      expect(reportSpy).not.toHaveBeenCalled();
    });

    it('reports once when the read outlasts every retry', () => {
      getRetrying();
      failWith504();
      for (const delay of [2000, 5000, 10000]) {
        jest.advanceTimersByTime(delay);
        failWith504();
      }

      expect(reportSpy).toHaveBeenCalledTimes(1);
      expect(reportSpy.mock.calls[0][0].status).toBe(504);
    });

    it('leaves a read that did not opt in to fail at once', () => {
      retryingHttp.get('https://api.test/api/me').subscribe({ error: () => undefined });
      retryingCtrl
        .expectOne('https://api.test/api/me')
        .flush(null, { status: 504, statusText: 'Gateway Timeout' });
      jest.advanceTimersByTime(20000);

      expect(reportSpy).toHaveBeenCalledTimes(1);
    });
  });
});
