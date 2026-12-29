import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../core/api';
import {
  AdminAction,
  AdminCatalogCategoryDto,
  AdminCatalogFeedDto,
  AdminUserDetailDto,
  AdminUserDto,
  AdminUserStatus,
  BundledCatalogInfo,
  CatalogImportCounts,
  ImportMode,
  PlannedTaskDto,
  RedisDecision,
  SelfUpdateStatusDto,
  StoppedDriverDto,
} from './admin.models';

@Injectable({ providedIn: 'root' })
export class AdminApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  tasks(): Observable<{ tasks: PlannedTaskDto[]; stopped: StoppedDriverDto | null }> {
    return this.http.get<{ tasks: PlannedTaskDto[]; stopped: StoppedDriverDto | null }>(
      `${this.base}/api/admin/tasks`,
    );
  }

  listUsers(): Observable<{ users: AdminUserDto[] }> {
    return this.http.get<{ users: AdminUserDto[] }>(`${this.base}/api/admin/users`);
  }

  act(id: number, action: AdminAction): Observable<{ status: AdminUserStatus }> {
    return this.http.post<{ status: AdminUserStatus }>(
      `${this.base}/api/admin/users/${id}/${action}`,
      {},
    );
  }

  userDetail(id: number): Observable<AdminUserDetailDto> {
    return this.http.get<AdminUserDetailDto>(`${this.base}/api/admin/users/${id}`);
  }

  startTrial(
    id: number,
    days: number,
  ): Observable<{ status: AdminUserStatus; trialEndsAt: string | null }> {
    return this.http.post<{ status: AdminUserStatus; trialEndsAt: string | null }>(
      `${this.base}/api/admin/users/${id}/trial`,
      { days },
    );
  }

  clearTrial(id: number): Observable<{ status: AdminUserStatus; trialEndsAt: string | null }> {
    return this.http.delete<{ status: AdminUserStatus; trialEndsAt: string | null }>(
      `${this.base}/api/admin/users/${id}/trial`,
    );
  }

  deleteUser(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/admin/users/${id}`);
  }

  setSubscriptionLimit(
    id: number,
    maxSubscriptions: number | null,
  ): Observable<{ maxSubscriptions: number | null }> {
    return this.http.put<{ maxSubscriptions: number | null }>(
      `${this.base}/api/admin/users/${id}/subscription-limit`,
      { maxSubscriptions },
    );
  }

  catalog(): Observable<{
    categories: AdminCatalogCategoryDto[];
    feeds: AdminCatalogFeedDto[];
  }> {
    return this.http.get<{ categories: AdminCatalogCategoryDto[]; feeds: AdminCatalogFeedDto[] }>(
      `${this.base}/api/admin/catalog`,
    );
  }

  saveCategory(
    id: number | null,
    body: Omit<AdminCatalogCategoryDto, 'id' | 'position'>,
  ): Observable<{ category: AdminCatalogCategoryDto }> {
    const url = `${this.base}/api/admin/catalog/categories${id === null ? '' : `/${id}`}`;
    return id === null
      ? this.http.post<{ category: AdminCatalogCategoryDto }>(url, body)
      : this.http.patch<{ category: AdminCatalogCategoryDto }>(url, body);
  }

  deleteCategory(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/admin/catalog/categories/${id}`);
  }

  reorderCategories(ids: number[]): Observable<void> {
    return this.http.patch<void>(`${this.base}/api/admin/catalog/categories/reorder`, { ids });
  }

  saveFeed(
    id: number | null,
    body: Omit<AdminCatalogFeedDto, 'id' | 'position'>,
  ): Observable<{ feed: AdminCatalogFeedDto }> {
    const url = `${this.base}/api/admin/catalog/feeds${id === null ? '' : `/${id}`}`;
    return id === null
      ? this.http.post<{ feed: AdminCatalogFeedDto }>(url, body)
      : this.http.patch<{ feed: AdminCatalogFeedDto }>(url, body);
  }

  deleteFeed(id: number): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/admin/catalog/feeds/${id}`);
  }

  reorderFeeds(ids: number[]): Observable<void> {
    return this.http.patch<void>(`${this.base}/api/admin/catalog/feeds/reorder`, { ids });
  }

  importCatalog(mode: ImportMode, document: string): Observable<CatalogImportCounts> {
    return this.http.post<CatalogImportCounts>(`${this.base}/api/admin/catalog/import`, {
      mode,
      document,
    });
  }

  bundledCatalog(): Observable<BundledCatalogInfo> {
    return this.http.get<BundledCatalogInfo>(`${this.base}/api/admin/catalog/bundled`);
  }

  importBundledCatalog(mode: ImportMode): Observable<CatalogImportCounts> {
    return this.http.post<CatalogImportCounts>(`${this.base}/api/admin/catalog/import/bundled`, {
      mode,
    });
  }

  updateStatus(): Observable<SelfUpdateStatusDto> {
    return this.http.get<SelfUpdateStatusDto>(`${this.base}/api/admin/update`);
  }

  requestUpdate(redis?: RedisDecision): Observable<SelfUpdateStatusDto> {
    const body = redis === undefined ? {} : { redis };
    return this.http.post<SelfUpdateStatusDto>(`${this.base}/api/admin/update`, body);
  }

  requestConfiguration(redis: RedisDecision): Observable<SelfUpdateStatusDto> {
    return this.http.post<SelfUpdateStatusDto>(`${this.base}/api/admin/update/configuration`, {
      redis,
    });
  }
}
