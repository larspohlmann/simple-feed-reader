import { Dialog } from '@angular/cdk/dialog';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../shared/icon/icon.component';
import { PillDirective } from '../../shared/pill/pill.directive';
import { injectOffline } from '../connectivity.service';
import { OfflineCheckDialogComponent } from './offline-check-dialog.component';

/** The host stays a live region while empty, so the switch is announced. */
@Component({
  selector: 'app-offline-pill',
  imports: [TranslocoPipe, IconComponent, PillDirective],
  templateUrl: './offline-pill.component.html',
  styleUrl: './offline-pill.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { role: 'status' },
})
export class OfflinePillComponent {
  private readonly dialog = inject(Dialog);
  protected readonly offline = injectOffline();

  protected openCheck(): void {
    this.dialog.open(OfflineCheckDialogComponent, { panelClass: 'app-dialog' });
  }
}
