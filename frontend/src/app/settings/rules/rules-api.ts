import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { PAGE_SIZE } from '../../reader/list/paging';
import { EntryDto } from '../../reader/models';
import { LabelAction, RuleAction, RuleCondition } from './rule';
import { RuleFeeds } from './rule-feeds';

/** All a client says about a rule; the server adds the rest. */
export interface RuleDraft extends RuleCondition, RuleFeeds {
  action: RuleAction;
  includeInDigest?: boolean;
}

export interface RuleDto extends RuleDraft {
  id: number;
  matchCount: number;
  matching: boolean;
  progress: number | null;
  includeInDigest: boolean;
}

export interface LabelRuleDto extends RuleDto {
  action: LabelAction;
}

/** A change to the rules that the server has taken. */
export type RuleChange =
  | { readonly type: 'saved'; readonly rule: RuleDto }
  | { readonly type: 'removed'; readonly ruleId: number };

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
  /** The rule that hides it; null when its mute went between two reads. */
  mutedBy: RuleCondition | null;
}

export interface MutedPostsPage {
  entries: MutedPostDto[];
  nextCursor: string | null;
  /** Only on a list narrowed to one rule: that rule, so the page is headed before any row lands. */
  rule?: RuleCondition;
}

@Injectable({ providedIn: 'root' })
export class RulesApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  list(): Observable<{ rules: RuleDto[] }> {
    return this.http.get<{ rules: RuleDto[] }>(`${this.base}/api/me/rules`);
  }

  add(rule: RuleDraft): Observable<{ rule: RuleDto }> {
    return this.http.post<{ rule: RuleDto }>(`${this.base}/api/me/rules`, rule);
  }

  change(id: number, rule: RuleDraft): Observable<{ rule: RuleDto }> {
    return this.http.put<{ rule: RuleDto }>(`${this.base}/api/me/rules/${id}`, rule);
  }

  setInDigest(id: number, includeInDigest: boolean): Observable<void> {
    return this.http.patch<void>(`${this.base}/api/me/rules/${id}`, { includeInDigest });
  }

  remove(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/me/rules/${id}`);
  }

  removeKeepingLabels(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/me/rules/${id}`, { params: { keepLabels: 1 } });
  }

  /** What the mute rules hide in every subscribed feed, read or not, newest first; `ruleId` narrows it to one rule's. */
  hiddenPosts(ruleId: number | null, cursor: string | null): Observable<MutedPostsPage> {
    let params = new HttpParams().set('view', 'all').set('muted', '1').set('limit', PAGE_SIZE);
    if (ruleId !== null) params = params.set('rule', ruleId);
    if (cursor !== null) params = params.set('cursor', cursor);
    return this.http.get<MutedPostsPage>(`${this.base}/api/entries`, { params });
  }
}
