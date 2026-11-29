import { Injectable, computed, inject } from '@angular/core';
import { Router } from '@angular/router';
import { ReaderRouteState } from './reader-route-state.service';

/** What the mutes hide, open over All items (#2649): Settings links here. The list beneath keeps its rows and
 *  its place; closing drops `muted` and keeps the list's URL. */
@Injectable()
export class MutedOverlay {
  private readonly router = inject(Router);
  private readonly routeState = inject(ReaderRouteState);

  /** The list beneath, whose mutes the layer lists. */
  readonly selection = this.routeState.selection;
  /** The one term the layer narrows to; null lists every term's. */
  readonly term = this.routeState.mutedTerm;
  readonly open = computed(
    () =>
      this.routeState.mutedOpen() &&
      this.routeState.storyId() === null &&
      this.selection().kind === 'all',
  );

  close(): void {
    void this.router.navigate(['/'], {
      queryParams: { muted: null, mutedTerm: null },
      queryParamsHandling: 'merge',
    });
  }
}
