import { ChangeDetectionStrategy, Component } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { isAppleMobile } from '../../reader/own-instance/app-link-platform';

export const TAILSCALE_HTTPS_GUIDE = 'https://tailscale.com/kb/1153/enabling-https';

interface StandaloneNavigator extends Navigator {
  readonly standalone?: boolean;
}

function runsFromHomeScreen(): boolean {
  return (
    window.matchMedia('(display-mode: standalone)').matches ||
    (navigator as StandaloneNavigator).standalone === true
  );
}

@Component({
  selector: 'app-offline-explanation',
  imports: [TranslocoPipe],
  templateUrl: './offline-explanation.component.html',
  styleUrl: './offline-explanation.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OfflineExplanationComponent {
  protected readonly tailscaleGuide = TAILSCALE_HTTPS_GUIDE;
  protected readonly showsHomeScreenHint = isAppleMobile(navigator) && !runsFromHomeScreen();
}
