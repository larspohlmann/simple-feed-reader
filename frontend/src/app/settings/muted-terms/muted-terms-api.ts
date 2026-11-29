import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { MutedTermKind } from '../../reader/muted/muted-term';

export interface MutedTermDto {
  id: number;
  kind: MutedTermKind;
  term: string;
  mutedCount: number;
  backfilling: boolean;
}

@Injectable({ providedIn: 'root' })
export class MutedTermsApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  list(): Observable<{ terms: MutedTermDto[] }> {
    return this.http.get<{ terms: MutedTermDto[] }>(`${this.base}/api/me/muted-terms`);
  }

  add(kind: MutedTermKind, term: string): Observable<{ term: MutedTermDto }> {
    return this.http.post<{ term: MutedTermDto }>(`${this.base}/api/me/muted-terms`, {
      kind,
      term,
    });
  }

  remove(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/me/muted-terms/${id}`);
  }
}
