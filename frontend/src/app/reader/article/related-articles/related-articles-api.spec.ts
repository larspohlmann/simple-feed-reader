import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../../core/api';
import { transientGatewayRetryInterceptor } from '../../../core/http/retry-transient-gateway-errors';
import { PAGE_SIZE } from '../../list/paging';
import { RelatedArticlesApi } from './related-articles-api';
import { RelatedTarget } from './related-articles.models';

describe('RelatedArticlesApi', () => {
  let api: RelatedArticlesApi;
  let ctrl: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([transientGatewayRetryInterceptor])),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(RelatedArticlesApi);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it('GETs the related story articles of an entry', () => {
    api.page({ kind: 'entry', id: 7 }).subscribe();
    const testRequest = ctrl.expectOne(
      `https://api.test/api/entries/7/story-related?limit=${PAGE_SIZE}`,
    );
    expect(testRequest.request.method).toBe('GET');
    testRequest.flush({ entries: [], nextCursor: null, memberCount: 0 });
  });

  it('POSTs a link for its related story articles, with the cursor and no address in the URL', () => {
    api.page({ kind: 'link', url: 'https://x.test/a?b=1' }, 'abc').subscribe();
    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/entries/story-related',
    );
    expect(testRequest.request.urlWithParams).toBe('https://api.test/api/entries/story-related');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({
      url: 'https://x.test/a?b=1',
      limit: PAGE_SIZE,
      cursor: 'abc',
    });
    testRequest.flush({ entries: [], nextCursor: null, memberCount: 0 });
  });

  it('GETs only the count with a limit of one', () => {
    api.page({ kind: 'entry', id: 7 }, null, 1).subscribe();
    ctrl
      .expectOne('https://api.test/api/entries/7/story-related?limit=1')
      .flush({ entries: [], nextCursor: null, memberCount: 2 });
  });

  it.each<[RelatedTarget, string]>([
    [{ kind: 'entry', id: 7 }, 'https://api.test/api/entries/7/story-related?limit=1'],
    [{ kind: 'link', url: 'https://x.test/a' }, 'https://api.test/api/entries/story-related'],
  ])('retries after a transient gateway error: %o', (target, url) => {
    jest.useFakeTimers();
    const pages: unknown[] = [];
    api.page(target, null, 1).subscribe((page) => pages.push(page));

    ctrl.expectOne(url).flush(null, { status: 503, statusText: 'Service Unavailable' });
    jest.advanceTimersByTime(2000);
    ctrl.expectOne(url).flush({ entries: [], nextCursor: null, memberCount: 2 });
    jest.useRealTimers();

    expect(pages).toHaveLength(1);
  });
});
