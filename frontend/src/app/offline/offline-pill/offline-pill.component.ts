import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ConnectivityService } from '../connectivity.service';

/** The header's "Offline" marker. The host stays a live region while empty, so the switch is announced. */
@Component({
  selector: 'app-offline-pill',
  imports: [TranslocoPipe],
  templateUrl: './offline-pill.component.html',
  styleUrl: './offline-pill.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { role: 'status' },
})
export class OfflinePillComponent {
  protected readonly offline = inject(ConnectivityService).offline;
}
