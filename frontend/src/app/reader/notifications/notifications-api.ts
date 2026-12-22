import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { retryingTransientGatewayErrors } from '../../core/http/retry-transient-gateway-errors';
import { SocialNetworkName } from '../../core/social-network';
import { NotificationCountDto } from './notification.models';
import { NotificationsPageDto } from './notification.models';

@Injectable({ providedIn: 'root' })
export class NotificationsApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  counts(): Observable<{ networks: NotificationCountDto[] }> {
    return this.http.get<{ networks: NotificationCountDto[] }>(
      `${this.base}/api/me/notifications/count`,
      { context: retryingTransientGatewayErrors() },
    );
  }

  page(network: SocialNetworkName, cursor: number | null): Observable<NotificationsPageDto> {
    let params = new HttpParams().set('network', network);
    if (cursor !== null) params = params.set('cursor', cursor);
    return this.http.get<NotificationsPageDto>(`${this.base}/api/me/notifications`, { params });
  }

  refresh(network: SocialNetworkName): Observable<void> {
    return this.http.post<void>(`${this.base}/api/me/notifications/refresh`, { network });
  }

  markSeen(network: SocialNetworkName, upTo: number): Observable<void> {
    return this.http.post<void>(`${this.base}/api/me/notifications/seen`, { network, upTo });
  }
}
