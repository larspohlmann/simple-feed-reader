import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../app/core/api';
import { ConnectivityService, OFFLINE_AFTER_MS } from '../app/offline/connectivity.service';

export interface ConnectivityHarness {
  service: ConnectivityService;
  http: HttpTestingController;
  failOpenProbes(): void;
  advance(milliseconds: number): void;
}

/** The real `ConnectivityService` on fake timers, in Automatic and up; `advance` fails every open probe after each second. */
export function setUpConnectivityService(): ConnectivityHarness {
  jest.useFakeTimers();
  TestBed.configureTestingModule({
    providers: [
      provideHttpClient(),
      provideHttpClientTesting(),
      { provide: API_BASE_URL, useValue: '' },
    ],
  });
  const service = TestBed.inject(ConnectivityService);
  const http = TestBed.inject(HttpTestingController);
  service.applySettings('automatic', OFFLINE_AFTER_MS);
  for (const probe of http.match('/api/health')) probe.flush({});
  const failOpenProbes = (): void => {
    for (const request of http.match('/api/health')) {
      request.error(new ProgressEvent('error'));
    }
  };
  const advance = (milliseconds: number): void => {
    for (let elapsed = 0; elapsed < milliseconds; elapsed += 1000) {
      jest.advanceTimersByTime(1000);
      failOpenProbes();
    }
  };
  return { service, http, failOpenProbes, advance };
}
