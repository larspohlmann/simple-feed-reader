import { Injectable, NgZone, inject, signal } from '@angular/core';
import { API_BASE_URL } from '../../core/api';

const CHANGE_MARKER_PATH = '/shared/change-marker.json';

/** The server rebuilds its list cache each minute (docs/list-cache.md), so a list read sooner may still be the old one. */
export const LIST_CACHE_CATCH_UP_MS = 90_000;

/** The static change marker the refresh moves on a real import (#720). Served
 *  straight off disk by the web server — no PHP, no JWT, no database — so a
 *  tick that finds it unmoved costs a conditional request and nothing more. */
@Injectable()
export class ContentChangeMarker {
  private readonly zone = inject(NgZone);
  private readonly apiBase = inject(API_BASE_URL);

  private readonly version = signal<string | null>(null);
  private lastToken: string | null = null;
  private lastTokenSeenAt = 0;

  /** Moves when an import is seen, and once more when the server's list cache has caught up with it. */
  readonly listsVersion = this.version.asReadonly();

  /** Read the marker OUTSIDE `HttpClient`: `authInterceptor` would attach a
   *  bearer token to this same-origin, no-auth-needed file. `no-cache` forces
   *  revalidation (a `304` costs bytes, not PHP). Null when missing or unreadable. */
  async read(): Promise<string | null> {
    try {
      const response = await fetch(`${this.apiBase}${CHANGE_MARKER_PATH}`, { cache: 'no-cache' });
      if (!response.ok) return null;
      const token = (await response.text()).trim();
      this.updateVersion(token);
      return token;
    } catch {
      return null;
    }
  }

  private updateVersion(token: string): void {
    if (token !== this.lastToken) {
      this.lastToken = token;
      this.lastTokenSeenAt = Date.now();
    }
    const caughtUp = Date.now() - this.lastTokenSeenAt >= LIST_CACHE_CATCH_UP_MS;
    const version = caughtUp ? `${token} caught up` : token;
    if (version === this.version()) return;
    this.zone.run(() => this.version.set(version));
  }
}
