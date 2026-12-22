import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { transientGatewayRetryInterceptor } from '../../core/http/retry-transient-gateway-errors';
import { NotificationsApi } from './notifications-api';

describe('NotificationsApi (#2240)', () => {
  let api: NotificationsApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([transientGatewayRetryInterceptor])),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(NotificationsApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    jest.useRealTimers();
    http.verify();
  });

  it("asks for a network's first page", () => {
    api.page('bluesky', null).subscribe();

    const request = http.expectOne('https://api.test/api/me/notifications?network=bluesky');
    expect(request.request.params.has('cursor')).toBe(false);
  });

  it('asks for the next page by cursor', () => {
    api.page('bluesky', 41).subscribe();

    http.expectOne('https://api.test/api/me/notifications?network=bluesky&cursor=41');
  });

  it('posts the seen position', () => {
    api.markSeen('mastodon', 77).subscribe();

    const request = http.expectOne('https://api.test/api/me/notifications/seen');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ network: 'mastodon', upTo: 77 });
  });

  it('posts a refresh for a network (#2502)', () => {
    api.refresh('lemmy').subscribe();

    const request = http.expectOne('https://api.test/api/me/notifications/refresh');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ network: 'lemmy' });
  });

  it('retries the unseen counts read after a 503 (#2914)', () => {
    jest.useFakeTimers();
    const url = 'https://api.test/api/me/notifications/count';
    const responses: unknown[] = [];
    api.counts().subscribe((response) => responses.push(response));

    http.expectOne(url).flush(null, { status: 503, statusText: 'Service Unavailable' });
    jest.advanceTimersByTime(2000);
    http.expectOne(url).flush({ networks: [] });

    expect(responses).toEqual([{ networks: [] }]);
  });
});
