import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable } from 'rxjs';
import { API_BASE_URL } from '../../../core/api';

export type DebugInformation = 'off' | 'admins' | 'everyone';
export type ListCacheStore = 'off' | 'filesystem' | 'redis';

export interface InstanceSettings {
  requireEmailConfirmation: boolean;
  requireApproval: boolean;
  mailEnabled: boolean;
  /** The external base URL used to build links in outgoing email, or null to
   *  fall back to the APP_FRONTEND_URL deploy env (#636). */
  publicBaseUrl: string | null;
  /** The deploy-time fallback used when publicBaseUrl is null. */
  publicBaseUrlDefault: string;
  /** The stored passkey relying-party id override, or null to derive it from
   *  publicBaseUrl's host (#624). */
  passkeyRpId: string | null;
  /** The stored passkey relying-party display name override, or null to fall
   *  back to "Simple Feed Reader" (#624). */
  passkeyRpName: string | null;
  /** Read-only: the relying-party id the server would actually use right
   *  now -- the stored override, or the derived host. Never sent back on a
   *  PUT; it exists so the UI can show the real value even when passkeyRpId
   *  is empty. */
  passkeyRpIdEffective: string;
  /** The instance-wide passkey sign-in switch (#624 follow-up). Off refuses
   *  every passkey endpoint server-side, regardless of what the frontend
   *  shows -- see PasskeySignInAvailability. */
  passkeySignInEnabled: boolean;
  /** The stored list-cache store (#2808); it may be one this install no longer offers. */
  listCacheStore: ListCacheStore;
  /** The stores this install can run the list cache on. */
  listCacheStoresOffered: ListCacheStore[];
  /** Who sees the list source and timings line (#2797). */
  debugInformation: DebugInformation;
}

/**
 * The full-replace PUT body (#624): leaving a setting out is a 422 (#1167).
 * `invalidateExistingPasskeys` is no stored setting: it confirms a relying-party id change
 * the server refused with a 409.
 */
export interface InstanceSettingsUpdate {
  requireEmailConfirmation: boolean;
  requireApproval: boolean;
  publicBaseUrl: string | null;
  passkeyRpId: string | null;
  passkeyRpName: string | null;
  invalidateExistingPasskeys: boolean;
  passkeySignInEnabled: boolean;
  listCacheStore: ListCacheStore;
  debugInformation: DebugInformation;
}

@Injectable({ providedIn: 'root' })
export class AdminSettingsApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  get(): Observable<InstanceSettings> {
    return this.http.get<InstanceSettings>(`${this.base}/api/admin/settings`);
  }

  update(update: InstanceSettingsUpdate): Observable<InstanceSettings> {
    return this.http.put<InstanceSettings>(`${this.base}/api/admin/settings`, update);
  }
}
