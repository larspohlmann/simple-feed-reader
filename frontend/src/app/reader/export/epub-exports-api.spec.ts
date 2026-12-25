import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { EpubExportsApi } from './epub-exports-api';

describe('EpubExportsApi', () => {
  let http: HttpTestingController;
  let api: EpubExportsApi;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    api = TestBed.inject(EpubExportsApi);
  });

  afterEach(() => http.verify());

  it('queues a labelled list with the label as a string', () => {
    api
      .queue({ collection: 'kept', label: 12, title: 'Kept' }, { maxAgeDays: 30, maxArticles: 50 })
      .subscribe();

    const request = http.expectOne('/api/exports/epub');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toStrictEqual({
      view: 'kept',
      label: '12',
      maxAgeDays: 30,
      maxArticles: 50,
    });
    request.flush({});
  });

  it('sends null for a whole list of any age', () => {
    api
      .queue(
        { collection: 'favorites', label: null, title: 'Favorites' },
        { maxAgeDays: null, maxArticles: 10 },
      )
      .subscribe();

    const request = http.expectOne('/api/exports/epub');
    expect(request.request.body).toStrictEqual({
      view: 'favorites',
      label: null,
      maxAgeDays: null,
      maxArticles: 10,
    });
    request.flush({});
  });

  it('lists the exports', () => {
    api.list().subscribe();

    const request = http.expectOne('/api/exports/epub');
    expect(request.request.method).toBe('GET');
    request.flush({ exports: [] });
  });

  it('downloads one export as a blob with its headers', () => {
    api.download(7).subscribe();

    const request = http.expectOne('/api/exports/epub/7/file');
    expect(request.request.method).toBe('GET');
    expect(request.request.responseType).toBe('blob');
    request.flush(new Blob());
  });

  it('retries one export', () => {
    api.retry(7).subscribe();

    const request = http.expectOne('/api/exports/epub/7/retry');
    expect(request.request.method).toBe('POST');
    request.flush({});
  });

  it('removes one export', () => {
    api.remove(7).subscribe();

    const request = http.expectOne('/api/exports/epub/7');
    expect(request.request.method).toBe('DELETE');
    request.flush(null);
  });
});
