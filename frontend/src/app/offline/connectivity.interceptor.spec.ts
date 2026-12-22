import {
  HttpClient,
  HttpEventType,
  provideHttpClient,
  withInterceptors,
} from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { throwError } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { connectivityInterceptor } from './connectivity.interceptor';
import { ConnectivityService, STALL_AFTER_MS } from './connectivity.service';

describe('connectivityInterceptor', () => {
  const noteFailure = jest.fn();
  const noteSuccess = jest.fn();
  let client: HttpClient;
  let http: HttpTestingController;

  afterEach(() => jest.useRealTimers());

  beforeEach(() => {
    noteFailure.mockClear();
    noteSuccess.mockClear();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([connectivityInterceptor])),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: ConnectivityService, useValue: { noteFailure, noteSuccess } },
      ],
    });
    client = TestBed.inject(HttpClient);
    http = TestBed.inject(HttpTestingController);
  });

  it('notes a failure for a status-0 error', () => {
    client.get('/api/entries').subscribe({ error: () => undefined });
    http.expectOne('/api/entries').error(new ProgressEvent('error'));
    expect(noteFailure).toHaveBeenCalledTimes(1);
    expect(noteSuccess).not.toHaveBeenCalled();
  });

  it('notes a success for a 500', () => {
    client.get('/api/entries').subscribe({ error: () => undefined });
    http.expectOne('/api/entries').flush('x', { status: 500, statusText: 'Server Error' });
    expect(noteSuccess).toHaveBeenCalledTimes(1);
    expect(noteFailure).not.toHaveBeenCalled();
  });

  it('notes a success for a 200', () => {
    client.get('/api/entries').subscribe();
    http.expectOne('/api/entries').flush({});
    expect(noteSuccess).toHaveBeenCalledTimes(1);
    expect(noteFailure).not.toHaveBeenCalled();
  });

  it('sends an API request past the service worker', () => {
    client.get('/api/entries').subscribe();
    const request = http.expectOne('/api/entries');
    expect(request.request.headers.has('ngsw-bypass')).toBe(true);
    request.flush({});
  });

  it('leaves a third-party request to the service worker', () => {
    client.get('https://example.org/x').subscribe();
    const request = http.expectOne('https://example.org/x');
    expect(request.request.headers.has('ngsw-bypass')).toBe(false);
    request.flush({});
  });

  it('ignores a status-0 failure of a third-party request', () => {
    client.get('https://example.org/x').subscribe({ error: () => undefined });
    http.expectOne('https://example.org/x').error(new ProgressEvent('error'));
    expect(noteFailure).not.toHaveBeenCalled();
    expect(noteSuccess).not.toHaveBeenCalled();
  });

  it('ignores an error that is not an HTTP error', () => {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(
          withInterceptors([
            connectivityInterceptor,
            () => throwError(() => new Error('not an HTTP error')),
          ]),
        ),
        { provide: API_BASE_URL, useValue: '' },
        { provide: ConnectivityService, useValue: { noteFailure, noteSuccess } },
      ],
    });
    TestBed.inject(HttpClient)
      .get('/api/entries')
      .subscribe({ error: () => undefined });
    expect(noteFailure).not.toHaveBeenCalled();
    expect(noteSuccess).not.toHaveBeenCalled();
  });

  it('notes a failure when a request stalls, without failing the request', () => {
    jest.useFakeTimers();
    const received = jest.fn();
    const failed = jest.fn();
    client.get('/api/entries').subscribe({ next: received, error: failed });
    jest.advanceTimersByTime(STALL_AFTER_MS);
    expect(noteFailure).toHaveBeenCalledTimes(1);
    expect(failed).not.toHaveBeenCalled();
    http.expectOne('/api/entries').flush({ items: [] });
    expect(received).toHaveBeenCalledWith({ items: [] });
    expect(noteSuccess).toHaveBeenCalledTimes(1);
  });

  const upload = () => {
    jest.useFakeTimers();
    client.post('/api/social/media/video', 'bytes', { reportProgress: true }).subscribe();
    return http.expectOne('/api/social/media/video');
  };
  const sendSlowly = (request: TestRequest) => {
    for (let loaded = 1; loaded <= 3; loaded++) {
      jest.advanceTimersByTime(STALL_AFTER_MS - 1);
      request.event({ type: HttpEventType.UploadProgress, loaded });
    }
  };

  it('notes nothing while a long upload keeps moving', () => {
    const request = upload();

    sendSlowly(request);

    expect(noteFailure).not.toHaveBeenCalled();
    expect(noteSuccess).not.toHaveBeenCalled();
    request.flush({});
    jest.advanceTimersByTime(STALL_AFTER_MS);
    expect(noteFailure).not.toHaveBeenCalled();
    expect(noteSuccess).toHaveBeenCalledTimes(1);
  });

  it('notes a failure once an upload stops moving', () => {
    const request = upload();
    sendSlowly(request);

    jest.advanceTimersByTime(STALL_AFTER_MS);

    expect(noteFailure).toHaveBeenCalledTimes(1);
    request.flush({});
  });

  it('notes nothing when a request settles before it stalls', () => {
    jest.useFakeTimers();
    client.get('/api/entries').subscribe();
    http.expectOne('/api/entries').flush({});
    jest.advanceTimersByTime(STALL_AFTER_MS);
    expect(noteFailure).not.toHaveBeenCalled();
  });

  it('notes nothing when a request is cancelled before it stalls', () => {
    jest.useFakeTimers();
    client.get('/api/entries').subscribe().unsubscribe();
    jest.advanceTimersByTime(STALL_AFTER_MS);
    expect(noteFailure).not.toHaveBeenCalled();
  });

  it('starts no stall timer for a third-party request', () => {
    jest.useFakeTimers();
    client.get('https://example.org/x').subscribe();
    jest.advanceTimersByTime(STALL_AFTER_MS);
    expect(noteFailure).not.toHaveBeenCalled();
    http.expectOne('https://example.org/x').flush({});
  });
});
