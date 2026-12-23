import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { MutedTermsApi } from './muted-terms-api';

describe('MutedTermsApi', () => {
  let api: MutedTermsApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    api = TestBed.inject(MutedTermsApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('lists the terms', () => {
    api.list().subscribe();
    const request = http.expectOne('/api/me/muted-terms');
    expect(request.request.method).toBe('GET');
    request.flush({ terms: [] });
  });

  it('posts the kind, the term as typed and its feeds', () => {
    api.add('words', '(g+)', { allFeeds: false, subscriptionIds: [4] }).subscribe();
    const request = http.expectOne('/api/me/muted-terms');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({
      kind: 'words',
      term: '(g+)',
      allFeeds: false,
      subscriptionIds: [4],
    });
    request.flush({ term: {} });
  });

  it("patches one term's feeds by id", () => {
    api.changeFeeds(7, { allFeeds: false, subscriptionIds: [4] }).subscribe();
    const request = http.expectOne('/api/me/muted-terms/7');
    expect(request.request.method).toBe('PATCH');
    expect(request.request.body).toEqual({ allFeeds: false, subscriptionIds: [4] });
    request.flush({ term: {} });
  });

  it('deletes one term by id', () => {
    api.remove(7).subscribe();
    const request = http.expectOne('/api/me/muted-terms/7');
    expect(request.request.method).toBe('DELETE');
    request.flush(null);
  });
});
