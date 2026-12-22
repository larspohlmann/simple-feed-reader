import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ProgressHairlineComponent } from '../../shared/progress-hairline/progress-hairline.component';
import { BackupRestoreRun } from './backup-restore-run';

/** How far the running restore is, on the backup page and in the pill the other pages show. */
@Component({
  selector: 'app-restore-progress',
  imports: [ProgressHairlineComponent, TranslocoPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (run.progress(); as progress) {
      <p>
        {{ 'settings.backup.restoringBackup' | transloco }}
        <!-- Hidden from the toast's live region, which would announce every part. -->
        <span aria-hidden="true"> · {{ 'settings.backup.progress' | transloco: progress }} </span>
      </p>
      <app-progress-hairline [active]="true" [value]="progress.done / progress.total" />
    }
  `,
  styleUrl: './restore-progress.component.scss',
})
export class RestoreProgressComponent {
  protected readonly run = inject(BackupRestoreRun);
}
