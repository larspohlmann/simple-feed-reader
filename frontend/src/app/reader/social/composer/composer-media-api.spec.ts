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

  it('sends the file with its facts in one request', () => {
    const file = new File(['x'], 'a.mp4', { type: 'video/mp4' });
    api
      .stageVideo(file, { width: 1920, height: 1080, durationMs: 0, preview: 'data:,frame' })
      .subscribe();

    const request = ctrl.expectOne(
      'https://api.test/api/social/media/video?width=1920&height=1080&durationMs=0',
    );
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toBe(file);
    expect(request.request.headers.get('Content-Type')).toBe('video/mp4');
    expect(request.request.reportProgress).toBe(true);
    request.flush({});
  });

  it('leaves unknown facts out, and names a type the browser did not', () => {
    const file = new File(['x'], 'a.mov');
    api
      .stageVideo(file, { width: null, height: null, durationMs: null, preview: null })
      .subscribe();

    const request = ctrl.expectOne('https://api.test/api/social/media/video');
    expect(request.request.headers.get('Content-Type')).toBe('application/octet-stream');
    request.flush({});
  });
});
