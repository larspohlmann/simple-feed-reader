import {
  HttpErrorResponse,
  HttpEventType,
  HttpInterceptorFn,
  HttpResponse,
} from '@angular/common/http';
import { inject } from '@angular/core';
import { defer, finalize, tap } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { ConnectivityService, PAST_SERVICE_WORKER, STALL_AFTER_MS } from './connectivity.service';

export const connectivityInterceptor: HttpInterceptorFn = (request, next) => {
  const connectivity = inject(ConnectivityService);
  const base = inject(API_BASE_URL);
  const isApi = request.url.startsWith(base || '/') || request.url.startsWith('/api');
  if (!isApi) {
    return next(request);
  }

  return defer(() => {
    const startStallTimer = () => setTimeout(() => connectivity.noteFailure(), STALL_AFTER_MS);
    let stall = startStallTimer();
    return next(request.clone({ setHeaders: PAST_SERVICE_WORKER })).pipe(
      tap({
        next: (event) => {
          if (event.type === HttpEventType.UploadProgress) {
            clearTimeout(stall);
            stall = startStallTimer();
          }
          if (event instanceof HttpResponse) {
            connectivity.noteSuccess();
          }
        },
        error: (error: unknown) => {
          if (!(error instanceof HttpErrorResponse)) {
            return;
          }
          if (error.status === 0) {
            connectivity.noteFailure();
          } else {
            connectivity.noteSuccess();
          }
        },
      }),
      finalize(() => clearTimeout(stall)),
    );
  });
};
