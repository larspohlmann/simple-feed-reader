import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { LabelChange, LabelCollection, LabelPill, LabelTalliesResponse } from './labels.models';

/** The reader's labels and which entries carry them. */
@Injectable({ providedIn: 'root' })
export class LabelsApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  tallies(): Observable<LabelTalliesResponse> {
    return this.http.get<LabelTalliesResponse>(`${this.base}/api/labels`);
  }

  create(name: string): Observable<LabelPill> {
    return this.http
      .post<{ label: LabelPill }>(`${this.base}/api/labels`, { name })
      .pipe(map((response) => response.label));
  }

  update(id: number, change: LabelChange): Observable<LabelPill> {
    return this.http
      .patch<{ label: LabelPill }>(`${this.base}/api/labels/${id}`, change)
      .pipe(map((response) => response.label));
  }

  reorder(collection: LabelCollection, labelIds: number[]): Observable<void> {
    return this.http.patch<void>(`${this.base}/api/labels/reorder`, { collection, labelIds });
  }

  remove(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/labels/${id}`);
  }

  attach(entryId: number, labelId: number): Observable<void> {
    return this.http.put<void>(this.entryLabelUrl(entryId, labelId), null);
  }

  /** Answers with the entries the label came off: a label a rule set is off the entry's copies too. */
  detach(entryId: number, labelId: number): Observable<number[]> {
    return this.http
      .delete<{ entryIds: number[] }>(this.entryLabelUrl(entryId, labelId))
      .pipe(map((response) => response.entryIds));
  }

  /** Marks every labelled article read, or those of one label, up to `until`. */
  markArticlesRead(labelId: number | undefined, until: string): Observable<void> {
    const list = labelId === undefined ? 'labeled' : `labeled/${labelId}`;
    return this.http.post<void>(`${this.base}/api/entries/${list}/mark-read`, { until });
  }

  private entryLabelUrl(entryId: number, labelId: number): string {
    return `${this.base}/api/entries/${entryId}/labels/${labelId}`;
  }
}
