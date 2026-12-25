import { HttpClient, HttpResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { ExportTarget } from './export-formats';

export type EpubExportStatus = 'queued' | 'preparing' | 'ready' | 'failed';

export interface EpubExportDto {
  id: number;
  name: string;
  status: EpubExportStatus;
  articleCount: number;
  preparedCount: number;
  sizeBytes: number | null;
  createdAt: string;
}

export interface EpubExportLimits {
  maxAgeDays: 1 | 7 | 30 | null;
  maxArticles: 10 | 25 | 50;
}

@Injectable({ providedIn: 'root' })
export class EpubExportsApi {
  private readonly http = inject(HttpClient);
  private readonly url = `${inject(API_BASE_URL)}/api/exports/epub`;

  queue(target: ExportTarget, limits: EpubExportLimits): Observable<{ export: EpubExportDto }> {
    return this.http.post<{ export: EpubExportDto }>(this.url, {
      view: target.collection,
      label: target.label === null ? null : String(target.label),
      ...limits,
    });
  }

  list(): Observable<{ exports: EpubExportDto[] }> {
    return this.http.get<{ exports: EpubExportDto[] }>(this.url);
  }

  download(id: number): Observable<HttpResponse<Blob>> {
    return this.http.get(`${this.url}/${id}/file`, { responseType: 'blob', observe: 'response' });
  }

  retry(id: number): Observable<{ export: EpubExportDto }> {
    return this.http.post<{ export: EpubExportDto }>(`${this.url}/${id}/retry`, null);
  }

  remove(id: number): Observable<void> {
    return this.http.delete<void>(`${this.url}/${id}`);
  }
}
