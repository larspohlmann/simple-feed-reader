import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../core/api';

@Injectable({ providedIn: 'root' })
export class OverdueTasksApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  overdueTasks(): Observable<{ overdue: number }> {
    return this.http.get<{ overdue: number }>(`${this.base}/api/admin/tasks/overdue-count`);
  }
}
