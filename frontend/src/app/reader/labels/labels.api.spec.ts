import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { LabelsApi } from './labels.api';

describe('LabelsApi', () => {
  it.each([
    ['every labelled article', undefined, 'labeled/mark-read'],
    ["one label's articles", 3, 'labeled/3/mark-read'],
  ])('marks %s read with only a watermark (#3228)', (_case, label, path) => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    const ctrl = TestBed.inject(HttpTestingController);
    TestBed.inject(LabelsApi).markArticlesRead(label, '2026-12-24T10:00:00Z').subscribe();

    const testRequest = ctrl.expectOne(`https://api.test/api/entries/${path}`);
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ until: '2026-12-24T10:00:00Z' });
    testRequest.flush(null);
  });
});
