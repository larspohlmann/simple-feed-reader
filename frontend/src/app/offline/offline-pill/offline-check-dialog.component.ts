import { A11yModule } from '@angular/cdk/a11y';
import { DialogRef } from '@angular/cdk/dialog';
import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { OverlayPanelComponent } from '../../shared/overlay-panel/overlay-panel.component';
import { ConnectivityService } from '../connectivity.service';
import { OfflineSettings } from '../offline-settings.service';

type CheckState = 'checking' | 'reachable' | 'unreachable';

@Component({
  selector: 'app-offline-check-dialog',
  imports: [A11yModule, TranslocoPipe, ButtonComponent, OverlayPanelComponent],
  templateUrl: './offline-check-dialog.component.html',
  styleUrl: './offline-check-dialog.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OfflineCheckDialogComponent {
  private readonly ref = inject<DialogRef<void>>(DialogRef);
  private readonly connectivity = inject(ConnectivityService);
  private readonly settings = inject(OfflineSettings);

  protected readonly state = signal<CheckState>('checking');

  constructor() {
    void this.check();
  }

  protected async check(): Promise<void> {
    this.state.set('checking');
    this.state.set((await this.connectivity.checkNow()) ? 'reachable' : 'unreachable');
  }

  protected goOnline(): void {
    if (this.connectivity.mode() === 'on') {
      this.settings.setMode('automatic');
    }
    this.connectivity.goOnline();
    this.ref.close();
  }

  protected close(): void {
    this.ref.close();
  }
}
