import { SocialNetworkName } from '../core/social-network';
import { SavedSearchDraft, SavedSearchesResponse } from './saved-search-api-shapes';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import { retryingTransientGatewayErrors } from '../core/http/retry-transient-gateway-errors';
import { PAGE_SIZE } from './list/paging';
import { refreshParams } from './refresh-params';
import { refreshScopeParams } from './refresh-scope-params';
import { SignedUrl } from './query/link-param';
import { RefreshScope } from './query/query';
import { ScopedMarkReadTarget } from './query/mark-read-target';
import { CompletedEntryDto, EntryDetailResponse } from './state/completed-entry';
import { CommentsResponse } from './entry-comment';
import {
  DiscoverResult,
  EntriesPage,
  EntryQuery,
  EntryStatePatch,
  FeedPreview,
  MoveFeedToTag,
  ReaderContent,
  RecommendationRunReport,
  RefreshReport,
  SavedSearchWire,
  SubscribeResult,
  SubscriptionDto,
  SubscriptionCountsResponse,
  SubscriptionsResponse,
  SubscriptionUpdate,
  EntryStateDto,
  TagDto,
  TagInput,
  TagUpdate,
} from './models';
import { listPageOf, ListPage } from './state/list-page';
import { StoryPageDto, TrendingWindow } from './trending/trending.models';
import { BulkSubscriptionUpdate } from './subscription-bulk';
import { TrendingApi } from './trending/trending-api';
import { DEFAULT_TRENDING_WINDOW } from './trending/trending-window';

export interface SubscribeRequest {
  url: string;
  format?: string;
  tagIds?: number[];
  title?: string;
}

@Injectable({ providedIn: 'root' })
export class ReaderApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly trendingApi = inject(TrendingApi);

  /** `trendingWindow` picks the window whose unopened Trending stories the answer counts. */
  subscriptions(trendingWindow: TrendingWindow): Observable<SubscriptionsResponse> {
    return this.http.get<SubscriptionsResponse>(`${this.base}/api/subscriptions`, {
      params: trendingWindowParams(trendingWindow),
      context: retryingTransientGatewayErrors(),
    });
  }

  /** The sidebar poll's cheap tick (#720): counts only, no feeds or tags. */
  subscriptionCounts(trendingWindow: TrendingWindow): Observable<SubscriptionCountsResponse> {
    return this.http.get<SubscriptionCountsResponse>(`${this.base}/api/subscriptions/counts`, {
      params: trendingWindowParams(trendingWindow),
      context: retryingTransientGatewayErrors(),
    });
  }

  subscribe(request: SubscribeRequest): Observable<SubscribeResult> {
    const { url, format, tagIds, title } = request;
    const body: SubscribeRequest = { url };
    if (format) body.format = format;
    // Omit an empty selection so the body stays byte-compatible with clients
    // (and tests) that never send tags.
    if (tagIds && tagIds.length > 0) body.tagIds = tagIds;
    if (title) body.title = title;
    return this.http.post<SubscribeResult>(`${this.base}/api/subscriptions`, body);
  }

  discoverFeeds(url: string): Observable<DiscoverResult> {
    return this.http.post<DiscoverResult>(`${this.base}/api/feeds/discover`, { url });
  }

  /** A single entry by id, full body included — lets a deep link open an entry
   *  not in the loaded page, and backs the reader body store. */
  entry(id: number): Observable<EntryDetailResponse> {
    return this.http.get<EntryDetailResponse>(`${this.base}/api/entries/${id}`);
  }

  entries(query: EntryQuery, cursor?: string | null): Observable<ListPage> {
    if (query.view === 'trending') {
      return this.trendingApi.page(query.window);
    }
    const { path, params } = listRequest(query, this.pageParams(query, cursor));
    return this.http
      .get<EntriesPage | StoryPageDto>(`${this.base}/api/entries${path}`, {
        params,
        context: retryingTransientGatewayErrors(),
      })
      .pipe(map(listPageOf));
  }

  private pageParams(query: EntryQuery, cursor?: string | null): HttpParams {
    let params = new HttpParams().set('limit', PAGE_SIZE);
    if (query.unread) params = params.set('unread', '1');
    if (query.order === 'oldest') params = params.set('order', 'asc');
    if (cursor) params = params.set('cursor', cursor);
    return params;
  }

  updateState(id: number, patch: EntryStatePatch): Observable<{ state: EntryStateDto }> {
    return this.http.patch<{ state: EntryStateDto }>(`${this.base}/api/entries/${id}/state`, patch);
  }

  markRead(target: ScopedMarkReadTarget, until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/mark-read`, { ...target, until });
  }

  markSearchRead(term: string, until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/search/mark-read`, { q: term, until });
  }

  /** For you names no scope: the list is the caller's own ranked feed, and the
   *  backend marks the picks by entry state rather than by watermark (#710). */
  markForYouRead(until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/for-you/mark-read`, { until });
  }

  markYourStreamRead(until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/your-stream/mark-read`, { until });
  }

  /** The combined saved-search list names no scope: the backend marks the
   *  matches by entry state, as the single-search mark-read does (#769). */
  markSavedSearchesRead(until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/saved-searches/mark-read`, { until });
  }

  markSingleSavedSearchRead(id: number, until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/saved-searches/${id}/mark-read`, {
      until,
    });
  }

  markTrendingStoryRead(id: number, until: string): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/trending-stories/${id}/mark-read`, {
      until,
    });
  }

  /** Mark an explicit set of entries read. Context-agnostic: the id list is
   *  self-describing, so it serves every list including the ranked ones. */
  markEntriesRead(ids: number[]): Observable<void> {
    return this.http.post<void>(`${this.base}/api/entries/mark-read-batch`, { ids });
  }

  /** Finishes the given pending entries (at most 25) and answers with what that filled in (#1502, #1551). */
  complete(ids: number[]): Observable<CompletedEntryDto[]> {
    return this.http
      .post<{ entries: CompletedEntryDto[] }>(`${this.base}/api/entries/complete`, { ids })
      .pipe(map((response) => response.entries));
  }

  readerContent(entryId: number): Observable<ReaderContent> {
    return this.http.get<ReaderContent>(`${this.base}/api/entries/${entryId}/reader`);
  }

  signedReaderContent(target: SignedUrl): Observable<ReaderContent> {
    return this.http.get<ReaderContent>(`${this.base}/api/reader`, {
      params: { url: target.url, token: target.token },
    });
  }

  comments(entryId: number, refresh = false): Observable<CommentsResponse> {
    return this.http.get<CommentsResponse>(`${this.base}/api/entries/${entryId}/comments`, {
      params: refreshParams(refresh),
    });
  }

  /** Omit the scope to refresh all the caller's due feeds; a scope narrows it to
   *  one feed, a tag, a network, a sidebar section, or the never-fetched feeds
   *  (a just-imported batch). */
  refresh(scope?: RefreshScope): Observable<RefreshReport> {
    return this.http.post<RefreshReport>(
      `${this.base}/api/refresh`,
      {},
      { params: refreshScopeParams(scope) },
    );
  }

  updateSubscription(
    id: number,
    body: SubscriptionUpdate,
  ): Observable<{ subscription: SubscriptionDto }> {
    return this.http.patch<{ subscription: SubscriptionDto }>(
      `${this.base}/api/subscriptions/${id}`,
      body,
    );
  }

  deleteSubscription(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/subscriptions/${id}`);
  }

  /** Move a feed between lists at the dropped position (see {@link MoveFeedToTag}). */
  moveFeedToTag(id: number, body: MoveFeedToTag): Observable<{ subscription: SubscriptionDto }> {
    return this.http.patch<{ subscription: SubscriptionDto }>(
      `${this.base}/api/subscriptions/${id}/move-to-tag`,
      body,
    );
  }

  /** Persist the untagged "Feeds" order. */
  reorderSubscriptions(subscriptionIds: number[]): Observable<void> {
    return this.http.patch<void>(`${this.base}/api/subscriptions/reorder`, { subscriptionIds });
  }

  /** Change tags and inclusion flags across many feeds in one request. */
  bulkUpdateSubscriptions(
    body: BulkSubscriptionUpdate,
  ): Observable<{ subscriptions: SubscriptionDto[] }> {
    return this.http.patch<{ subscriptions: SubscriptionDto[] }>(
      `${this.base}/api/subscriptions/bulk`,
      body,
    );
  }

  /** Unsubscribe from many feeds in one request; answers how many went. */
  bulkUnsubscribe(subscriptionIds: number[]): Observable<{ removed: number }> {
    return this.http.post<{ removed: number }>(`${this.base}/api/subscriptions/bulk-unsubscribe`, {
      subscriptionIds,
    });
  }

  tags(): Observable<{ tags: TagDto[] }> {
    return this.http.get<{ tags: TagDto[] }>(`${this.base}/api/tags`);
  }

  createTag(body: TagInput): Observable<{ tag: TagDto }> {
    return this.http.post<{ tag: TagDto }>(`${this.base}/api/tags`, body);
  }

  updateTag(id: number, body: TagUpdate): Observable<{ tag: TagDto }> {
    return this.http.patch<{ tag: TagDto }>(`${this.base}/api/tags/${id}`, body);
  }

  deleteTag(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/tags/${id}`);
  }

  /** Persist one sibling set's order: all roots, or all children of one parent. */
  reorderTags(tagIds: readonly number[]): Observable<{ tags: TagDto[] }> {
    return this.http.patch<{ tags: TagDto[] }>(`${this.base}/api/tags/reorder`, { tagIds });
  }

  /** Persist the order of feeds within one tag. */
  setTagFeedOrder(tagId: number, subscriptionIds: number[]): Observable<void> {
    return this.http.patch<void>(`${this.base}/api/tags/${tagId}/feed-order`, { subscriptionIds });
  }

  savedSearches(): Observable<SavedSearchesResponse> {
    return this.http.get<SavedSearchesResponse>(`${this.base}/api/saved-searches`, {
      context: retryingTransientGatewayErrors(),
    });
  }

  includeNetworkInSavedSearches(network: SocialNetworkName): Observable<void> {
    return this.http.put<void>(
      `${this.base}/api/saved-searches/included-networks/${network}`,
      null,
    );
  }

  excludeNetworkFromSavedSearches(network: SocialNetworkName): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/saved-searches/included-networks/${network}`);
  }

  createSavedSearch(body: SavedSearchDraft): Observable<{ savedSearch: SavedSearchWire }> {
    return this.http.post<{ savedSearch: SavedSearchWire }>(
      `${this.base}/api/saved-searches`,
      body,
    );
  }

  deleteSavedSearch(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/saved-searches/${id}`);
  }

  updateSavedSearch(
    id: number,
    body: { includeInDigest: boolean },
  ): Observable<{ savedSearch: SavedSearchWire }> {
    return this.http.patch<{ savedSearch: SavedSearchWire }>(
      `${this.base}/api/saved-searches/${id}`,
      body,
    );
  }

  /** Preview a candidate feed's contents before subscribing. */
  previewFeed(url: string, format?: string): Observable<{ feed: FeedPreview }> {
    return this.http.post<{ feed: FeedPreview }>(
      `${this.base}/api/feeds/preview`,
      format ? { url, format } : { url },
    );
  }

  /** Start a new for-you recommendation run. */
  startRecommendations(): Observable<RecommendationRunReport> {
    return this.http.post<RecommendationRunReport>(`${this.base}/api/recommendations/runs`, {});
  }

  /** Resume the latest failed run at the batch that failed. 409s when there is
   *  no failed run to resume. */
  resumeRecommendations(): Observable<RecommendationRunReport> {
    return this.http.post<RecommendationRunReport>(
      `${this.base}/api/recommendations/runs/resume`,
      {},
    );
  }

  /** Advance the in-flight recommendation run by one batch. */
  tickRecommendations(): Observable<RecommendationRunReport> {
    return this.http.post<RecommendationRunReport>(
      `${this.base}/api/recommendations/runs/tick`,
      {},
    );
  }

  /** Stops the in-flight run at the user's request. Refuses with a 409 when
   *  nothing is running. This does not cancel the provider call already in
   *  flight -- that spend is committed -- it stops every call after it. */
  stopRecommendations(): Observable<RecommendationRunReport> {
    return this.http.post<RecommendationRunReport>(
      `${this.base}/api/recommendations/runs/stop`,
      {},
    );
  }

  /** The recommendation run in flight, if any -- used to resume a poll loop on boot. */
  currentRecommendations(): Observable<RecommendationRunReport> {
    return this.http.get<RecommendationRunReport>(`${this.base}/api/recommendations/runs/current`);
  }

  /** Deletes every persisted for-you recommendation. Refuses with a 409
   *  while a run is pending or running -- purging out from under an
   *  in-flight run would leave it writing picks nobody can see. */
  purgeRecommendations(): Observable<RecommendationRunReport> {
    return this.http.delete<RecommendationRunReport>(`${this.base}/api/recommendations/runs`);
  }
}

/** The server counts the day when no window is named, so the day is left out of the URL. */
function trendingWindowParams(trendingWindow: TrendingWindow): HttpParams {
  const params = new HttpParams();
  return trendingWindow === DEFAULT_TRENDING_WINDOW
    ? params
    : params.set('trendingWindow', trendingWindow);
}

/** Which entries endpoint a list query reads, and what it adds to the page params. */
function listRequest(query: EntryQuery, page: HttpParams): { path: string; params: HttpParams } {
  if (query.storyId != null) {
    return { path: `/trending-stories/${query.storyId}`, params: page };
  }
  if (query.savedSearchId != null) {
    return { path: `/saved-searches/${query.savedSearchId}`, params: page };
  }
  if (query.q) return { path: '/search', params: page.set('q', query.q) };
  if (query.view === 'your-stream') return { path: '/your-stream', params: page };
  if (query.view === 'saved-searches') return { path: '/saved-searches', params: page };
  return { path: '', params: mainListParams(query, page) };
}

/** The main list's view and the feeds it is narrowed to, beside the page params. */
function mainListParams(query: EntryQuery, params: HttpParams): HttpParams {
  let listParams = params.set('view', query.view);
  if (query.subscription != null) listParams = listParams.set('subscription', query.subscription);
  if (query.tag != null) listParams = listParams.set('tag', query.tag);
  if (query.network != null) listParams = listParams.set('network', query.network);
  if (query.feedKind != null) listParams = listParams.set('feedKind', query.feedKind);
  if (query.group != null) listParams = listParams.set('group', query.group);
  if (query.label != null) listParams = listParams.set('label', query.label);
  if (query.muted) listParams = listParams.set('muted', '1');
  return listParams;
}
