import { Injectable, computed, inject } from '@angular/core';
import { Router } from '@angular/router';
import { offersMutedChip } from '../query/query';
import { ReaderRouteState } from './reader-route-state.service';

/** What a feed list's mutes hide, open over that list (#2649). The list beneath keeps its rows and its place;
 *  closing drops `muted` and keeps the list's URL. */
@Injectable()
export class MutedOverlay {
  private readonly router = inject(Router);
  private readonly routeState = inject(ReaderRouteState);

  /** The list beneath, whose mutes the layer lists. */
  readonly selection = this.routeState.selection;
  readonly open = computed(
    () =>
      this.routeState.mutedOpen() &&
      this.routeState.storyId() === null &&
      offersMutedChip(this.selection()),
  );

  close(): void {
    void this.router.navigate(['/'], {
      queryParams: { muted: null },
      queryParamsHandling: 'merge',
    });
  }
}
