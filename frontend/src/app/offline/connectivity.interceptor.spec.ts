import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../core/api';
import { connectivityInterceptor } from './connectivity.interceptor';
import { ConnectivityService } from './connectivity.service';

describe('connectivityInterceptor', () => {
  const noteFailure = jest.fn();
  const noteSuccess = jest.fn();
  let client: HttpClient;
  let http: HttpTestingController;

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

  it('ignores a status-0 failure of a third-party request', () => {
    client.get('https://example.org/x').subscribe({ error: () => undefined });
    http.expectOne('https://example.org/x').error(new ProgressEvent('error'));
    expect(noteFailure).not.toHaveBeenCalled();
    expect(noteSuccess).not.toHaveBeenCalled();
  });
});
