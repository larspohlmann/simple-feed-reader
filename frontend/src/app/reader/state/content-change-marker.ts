import { Injectable, NgZone, inject, signal } from '@angular/core';
import { API_BASE_URL } from '../../core/api';

const CHANGE_MARKER_PATH = '/shared/change-marker.json';

/** The static change marker the refresh moves on a real import (#720). Served
 *  straight off disk by the web server — no PHP, no JWT, no database — so a
 *  tick that finds it unmoved costs a conditional request and nothing more. */
@Injectable()
export class ContentChangeMarker {
  private readonly zone = inject(NgZone);
  private readonly apiBase = inject(API_BASE_URL);

  private readonly lastRead = signal<string | null>(null);

  /** The marker as last read; null until a read succeeds. */
  readonly token = this.lastRead.asReadonly();

  /** Read the marker OUTSIDE `HttpClient`: `authInterceptor` would attach a
   *  bearer token to this same-origin, no-auth-needed file. `no-cache` forces
   *  revalidation (a `304` costs bytes, not PHP). Null when missing or unreadable. */
  async read(): Promise<string | null> {
    try {
      const response = await fetch(`${this.apiBase}${CHANGE_MARKER_PATH}`, { cache: 'no-cache' });
      if (!response.ok) return null;
      const token = (await response.text()).trim();
      this.zone.run(() => this.lastRead.set(token));
      return token;
    } catch {
      return null;
    }
  }
}
