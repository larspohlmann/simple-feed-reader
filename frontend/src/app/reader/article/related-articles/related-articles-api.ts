import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../../core/api';
import { retryingTransientGatewayErrors } from '../../../core/http/retry-transient-gateway-errors';
import { PAGE_SIZE } from '../../list/paging';
import { RelatedArticlesPage, RelatedTarget } from './related-articles.models';

/** The other articles of the Trending stories an entry or a link belongs to. */
@Injectable({ providedIn: 'root' })
export class RelatedArticlesApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  page(
    target: RelatedTarget,
    cursor?: string | null,
    limit = PAGE_SIZE,
  ): Observable<RelatedArticlesPage> {
    const path = target.kind === 'entry' ? `${target.id}/story-related` : 'story-related';
    let params = new HttpParams().set('limit', limit);
    if (target.kind === 'link') params = params.set('url', target.url);
    if (cursor) params = params.set('cursor', cursor);
    return this.http.get<RelatedArticlesPage>(`${this.base}/api/entries/${path}`, {
      params,
      context: retryingTransientGatewayErrors(),
    });
  }
}
