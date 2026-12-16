import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../core/api';
import { OpenedPageApi, OpenedUrl } from './opened-page-api';

describe('OpenedPageApi', () => {
  let api: OpenedPageApi;
  let ctrl: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(OpenedPageApi);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it('POSTs the URL to open', () => {
    let received: OpenedUrl | undefined;
    api.openUrl('https://news.test/a?b=1#part').subscribe((opened) => (received = opened));

    const testRequest = ctrl.expectOne('https://api.test/api/reader/open');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({ url: 'https://news.test/a?b=1#part' });
    testRequest.flush({ entryId: 12, link: null });

    expect(received).toEqual({ entryId: 12, link: null });
  });

  it('POSTs a signed url to save with its mark', () => {
    let received: { entryId: number } | undefined;
    api
      .savePage({ url: 'https://news.test/a', token: 'signed' }, 'kept')
      .subscribe((saved) => (received = saved));

    const testRequest = ctrl.expectOne('https://api.test/api/reader/save');
    expect(testRequest.request.method).toBe('POST');
    expect(testRequest.request.body).toEqual({
      url: 'https://news.test/a',
      token: 'signed',
      mark: 'kept',
    });
    testRequest.flush({ entryId: 12 });

    expect(received).toEqual({ entryId: 12 });
  });
});
