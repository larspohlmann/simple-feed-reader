import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { PAGE_SIZE } from '../../reader/list/paging';
import { EntryDto } from '../../reader/models';
import { MutedTermKind, MutedTermLabel } from './muted-term';
import { MutedTermFeeds } from './muted-term-feeds';

export interface MutedTermDto extends MutedTermFeeds {
  id: number;
  kind: MutedTermKind;
  term: string;
  mutedCount: number;
  backfilling: boolean;
}

/** One post a mute hides, as the muted list's row shows it: where it comes from, its picture and its mute. */
export interface MutedPostDto extends Pick<
  EntryDto,
  | 'id'
  | 'title'
  | 'source'
  | 'publishedAt'
  | 'createdAt'
  | 'author'
  | 'poster'
  | 'faviconUrl'
  | 'imageUrl'
  | 'community'
  | 'discussionHomeUrl'
  | 'subscriptionId'
> {
  /** The term that hides it; null when its mute went between two reads. */
  mutedBy: MutedTermLabel | null;
}

export interface MutedPostsPage {
  entries: MutedPostDto[];
  nextCursor: string | null;
  /** Only on a list narrowed to one term: that term, so the page is headed before any row lands. */
  mutedTerm?: MutedTermLabel;
}

@Injectable({ providedIn: 'root' })
export class MutedTermsApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  list(): Observable<{ terms: MutedTermDto[] }> {
    return this.http.get<{ terms: MutedTermDto[] }>(`${this.base}/api/me/muted-terms`);
  }

  add(
    kind: MutedTermKind,
    term: string,
    feeds: MutedTermFeeds,
  ): Observable<{ term: MutedTermDto }> {
    return this.http.post<{ term: MutedTermDto }>(`${this.base}/api/me/muted-terms`, {
      kind,
      term,
      ...feeds,
    });
  }

  changeFeeds(id: number, feeds: MutedTermFeeds): Observable<{ term: MutedTermDto }> {
    return this.http.patch<{ term: MutedTermDto }>(`${this.base}/api/me/muted-terms/${id}`, feeds);
  }

  remove(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/me/muted-terms/${id}`);
  }

  /** What the mutes hide in every subscribed feed, read or not, newest first; `term` narrows it to one term's. */
  hiddenPosts(term: number | null, cursor: string | null): Observable<MutedPostsPage> {
    let params = new HttpParams().set('view', 'all').set('muted', '1').set('limit', PAGE_SIZE);
    if (term !== null) params = params.set('mutedTerm', term);
    if (cursor !== null) params = params.set('cursor', cursor);
    return this.http.get<MutedPostsPage>(`${this.base}/api/entries`, { params });
  }
}
