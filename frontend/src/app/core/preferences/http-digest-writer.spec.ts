import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../api';
import { DigestImageCheckResult } from './digest-writer';
import { HttpDigestWriter } from './http-digest-writer';

describe('HttpDigestWriter', () => {
  let http: HttpTestingController;
  let writer: HttpDigestWriter;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    writer = TestBed.inject(HttpDigestWriter);
  });

  afterEach(() => http.verify());

  function checkImageAddress(imageBaseUrl: string | null) {
    const results: DigestImageCheckResult[] = [];
    writer.checkImageAddress(imageBaseUrl).subscribe((result) => results.push(result));
    const request: TestRequest = http.expectOne('https://api.test/api/me/digest/image-check');
    return { request, results };
  }

  it.each(['https://images.example.com', null])('asks the server to check %s', (imageBaseUrl) => {
    const { request } = checkImageAddress(imageBaseUrl);
    request.flush({ result: 'works' });

    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ imageBaseUrl });
  });

  it.each<DigestImageCheckResult>(['works', 'not_public', 'no_answer', 'wrong_answer'])(
    'passes the verdict %s on',
    (result) => {
      const { request, results } = checkImageAddress(null);
      request.flush({ result });

      expect(results).toEqual([result]);
    },
  );

  it.each([422, 429, 500, 504])('says a check answered with %i failed', (status) => {
    const { request, results } = checkImageAddress(null);
    request.flush(null, { status, statusText: 'Error' });

    expect(results).toEqual(['failed']);
  });

  it('says a check without a connection failed', () => {
    const { request, results } = checkImageAddress(null);
    request.error(new ProgressEvent('error'));

    expect(results).toEqual(['failed']);
  });
});
