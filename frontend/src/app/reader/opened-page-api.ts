import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { SignedUrl } from './query/link-param';

/** The user's own entry for a URL, else the URL signed for the link reader; exactly one is set. */
export interface OpenedUrl {
  readonly entryId: number | null;
  readonly link: { readonly url: string; readonly readerToken: string } | null;
}

/** The mark a link page is saved with. */
export type PageMark = 'favorite' | 'kept';

@Injectable({ providedIn: 'root' })
export class OpenedPageApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  /** Answers with the user's article of the page, saved now unless they had one. */
  savePage(target: SignedUrl, mark: PageMark): Observable<{ entryId: number }> {
    return this.http.post<{ entryId: number }>(`${this.base}/api/reader/save`, {
      url: target.url,
      token: target.token,
      mark,
    });
  }

  openUrl(url: string): Observable<OpenedUrl> {
    return this.http.post<OpenedUrl>(`${this.base}/api/reader/open`, { url });
  }
}
