import { HttpErrorResponse, HttpInterceptorFn, HttpResponse } from '@angular/common/http';
import { inject } from '@angular/core';
import { tap } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { ConnectivityService } from './connectivity.service';

export const connectivityInterceptor: HttpInterceptorFn = (request, next) => {
  const connectivity = inject(ConnectivityService);
  const base = inject(API_BASE_URL);
  const isApi = request.url.startsWith(base ? base : '/') || request.url.startsWith('/api');
  if (!isApi) {
    return next(request);
  }

  return next(request).pipe(
    tap({
      next: (event) => {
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
  );
};
