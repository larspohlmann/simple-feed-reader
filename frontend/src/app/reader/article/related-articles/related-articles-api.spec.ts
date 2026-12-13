import { TestBed } from '@angular/core/testing';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../../core/api';
import { transientGatewayRetryInterceptor } from '../../../core/http/retry-transient-gateway-errors';
import { PAGE_SIZE } from '../../list/paging';
import { RelatedArticlesApi } from './related-articles-api';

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

  it('GETs the related story articles of a link, with the cursor', () => {
    api.page({ kind: 'link', url: 'https://x.test/a?b=1' }, 'abc').subscribe();
    const testRequest = ctrl.expectOne(
      (request) => request.url === 'https://api.test/api/entries/story-related',
    );
    expect(testRequest.request.params.get('url')).toBe('https://x.test/a?b=1');
    expect(testRequest.request.params.get('limit')).toBe(String(PAGE_SIZE));
    expect(testRequest.request.params.get('cursor')).toBe('abc');
    testRequest.flush({ entries: [], nextCursor: null, memberCount: 0 });
  });

  it('GETs only the count with a limit of one', () => {
    api.page({ kind: 'entry', id: 7 }, null, 1).subscribe();
    ctrl
      .expectOne('https://api.test/api/entries/7/story-related?limit=1')
      .flush({ entries: [], nextCursor: null, memberCount: 2 });
  });

  it('retries after a transient gateway error', () => {
    jest.useFakeTimers();
    const pages: unknown[] = [];
    api.page({ kind: 'entry', id: 7 }, null, 1).subscribe((page) => pages.push(page));
    const url = 'https://api.test/api/entries/7/story-related?limit=1';

    ctrl.expectOne(url).flush(null, { status: 503, statusText: 'Service Unavailable' });
    jest.advanceTimersByTime(2000);
    ctrl.expectOne(url).flush({ entries: [], nextCursor: null, memberCount: 2 });
    jest.useRealTimers();

    expect(pages).toHaveLength(1);
  });
});
