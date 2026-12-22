import { Injectable, effect, inject, untracked } from '@angular/core';
import { Router } from '@angular/router';
import { TranslocoService } from '@jsverse/transloco';
import { ToastService } from '../../shared/toast/toast.service';
import { BackupRestoreRun, RestoreRunOutcome } from './backup-restore-run';
import { RestoreProgressComponent } from './restore-progress.component';

/** Follows a restore whose page was left: its progress in the app-wide toast, then how it ended. */
@Injectable({ providedIn: 'root' })
export class BackupRestorePill {
  private readonly run = inject(BackupRestoreRun);
  private readonly toast = inject(ToastService);
  private readonly router = inject(Router);
  private readonly transloco = inject(TranslocoService);

  private following = false;

  constructor() {
    effect(() => {
      if (this.run.running()) return;
      untracked(() => this.reportEnd(this.run.outcome()));
    });
  }

  follow(): void {
    if (!this.run.running()) return;
    this.following = true;
    this.toast.show({
      content: RestoreProgressComponent,
      ...this.linkToPage(),
      durationMs: null,
      width: 'fixed',
    });
  }

  unfollow(): void {
    if (!this.following) return;
    this.following = false;
    this.toast.dismiss();
  }

  private reportEnd(outcome: RestoreRunOutcome | null): void {
    if (!this.following) return;
    this.unfollow();
    if (outcome?.kind === 'completed') {
      this.toast.show({
        message: this.transloco.translate('settings.backup.restoreFinished'),
        ...this.linkToPage(),
      });
    }
    if (outcome?.kind === 'stopped') {
      this.toast.show({
        message: this.transloco.translate('settings.backup.restoreStopped'),
        ...this.linkToPage(),
        durationMs: null,
      });
    }
  }

  private linkToPage(): { actionLabel: string; action: () => void } {
    return {
      actionLabel: this.transloco.translate('settings.backup.showRestore'),
      action: () => void this.router.navigateByUrl('/settings/import'),
    };
  }
}
