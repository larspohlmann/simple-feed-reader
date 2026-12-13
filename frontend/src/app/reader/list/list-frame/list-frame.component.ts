import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  inject,
  input,
  output,
  viewChild,
} from '@angular/core';
import { Router } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { Problem } from '../../../core/problem';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { OfflineLibrary } from '../../../offline/library/offline-library.service';
import { OfflineSettings } from '../../../offline/offline-settings.service';
import { selectionQueryParams } from '../../query/selection-params';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { PaneBarComponent } from '../../../shared/pane-bar/pane-bar.component';

/** A list's chrome held over its column — floating header, error banner, corner frame —
 *  with the rows projected between. */
@Component({
  selector: 'app-list-frame',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, ErrorBannerComponent, PaneBarComponent],
  templateUrl: './list-frame.component.html',
  styleUrl: './list-frame.component.scss',
})
export class ListFrameComponent {
  readonly problem = input<Problem | null>(null);
  readonly collapsed = input(false);
  readonly retry = output<void>();
  readonly dismiss = output<void>();

  readonly header = viewChild.required('header', { read: ElementRef<HTMLElement> });

  protected readonly connectivity = inject(ConnectivityService);

  /** Offline, a lost connection is the badge's to say; the list's banner would only repeat it. */
  protected readonly shownProblem = computed(() => {
    const problem = this.problem();
    return problem?.status === 0 && this.connectivity.offline() ? null : problem;
  });

  private readonly library = inject(OfflineLibrary);
  private readonly settings = inject(OfflineSettings);

  /** In off mode the switch is offered only when the device holds a past sync to read (#2880). */
  protected readonly offersOfflineSwitch = computed(() => {
    const mode = this.connectivity.mode();
    return mode === 'automatic' || (mode === 'off' && this.library.stats().items > 0);
  });

  private readonly router = inject(Router);
  private readonly host: HTMLElement = inject(ElementRef).nativeElement;

  /** Kept is the one list stored on the device, so it is where offline reading starts. */
  protected switchToOffline(): void {
    if (this.connectivity.mode() === 'off') {
      this.settings.setMode('on');
    } else {
      this.connectivity.goOffline();
    }
    void this.router.navigate(['/'], {
      queryParams: selectionQueryParams({ view: 'kept' }),
      queryParamsHandling: 'merge',
    });
  }

  /** `--list-bar-h` only while expanded: the collapsed height would shrink the rows'
   *  reservation and bring back the jump this replaces (#87). `--list-bar-current-h`
   *  always, for what hangs off the header's lower edge (#2917). */
  protected publishBarHeight(height: number): void {
    this.host.style.setProperty('--list-bar-current-h', `${height}px`);
    if (!this.collapsed()) this.host.style.setProperty('--list-bar-h', `${height}px`);
  }
}
