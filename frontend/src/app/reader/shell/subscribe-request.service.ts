import { Injectable, computed, effect, inject, untracked } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { RefreshActions } from './refresh-actions.service';

/** Opens feed discovery for the page a `?subscribe=` address names, then drops the parameter. */
@Injectable()
export class SubscribeRequest {
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly refresh = inject(RefreshActions);
  private readonly auth = inject(AuthService);

  private readonly queryParameters = injectQueryParameters();
  private readonly requestedUrl = computed(() => this.queryParameters().get('subscribe'));

  constructor() {
    effect(() => {
      const url = this.requestedUrl();
      // The loaded user, not a stored token: an expired token must keep `?subscribe=` for the sign-in return.
      if (url === null || this.auth.user() === null) return;
      untracked(() => this.discover(url));
    });
  }

  private discover(url: string): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { subscribe: null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
    if (url !== '') this.refresh.discoverFeeds(url);
  }
}
