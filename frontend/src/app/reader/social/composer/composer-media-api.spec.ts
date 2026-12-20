import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../../core/api';
import { ComposerMediaApi } from './composer-media-api';

describe('ComposerMediaApi', () => {
  let api: ComposerMediaApi;
  let ctrl: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    api = TestBed.inject(ComposerMediaApi);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  it('POSTs the file itself with its own content type', () => {
    const file = new File(['x'], 'a.png', { type: 'image/png' });
    api.stageFile(file).subscribe();

    const request = ctrl.expectOne('https://api.test/api/social/media');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toBe(file);
    expect(request.request.headers.get('Content-Type')).toBe('image/png');
    request.flush({});
  });

  it('POSTs the address as JSON', () => {
    api.stageUrl('https://example.com/a.png').subscribe();

    const request = ctrl.expectOne('https://api.test/api/social/media/url');
    expect(request.request.body).toEqual({ url: 'https://example.com/a.png' });
    request.flush({});
  });
});
