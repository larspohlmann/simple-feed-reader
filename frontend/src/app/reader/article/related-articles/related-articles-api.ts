import { HttpClient } from '@angular/common/http';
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
    const paging = { limit, ...(cursor && { cursor }) };
    const context = retryingTransientGatewayErrors();
    return target.kind === 'entry'
      ? this.http.get<RelatedArticlesPage>(`${this.base}/api/entries/${target.id}/story-related`, {
          params: paging,
          context,
        })
      : this.http.post<RelatedArticlesPage>(
          `${this.base}/api/entries/story-related`,
          { url: target.url, ...paging },
          { context },
        );
  }
}
