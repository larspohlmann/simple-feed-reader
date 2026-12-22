import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { firstValueFrom } from 'rxjs';
import { Problem, REQUEST_TOO_LARGE, parseProblemAsync } from '../../core/problem';
import { filenameFromContentDisposition, saveAs } from '../../core/download/save-as';
import { downloadOpmlExport } from '../import/opml-export';
import { LanguageService } from '../../core/i18n/language.service';
import { formatLongDate } from '../../reader/format';
import { RestorePreview, RestoreResult } from '../settings.models';
import { SettingsApi } from '../settings-api';
import { RefreshService } from '../../reader/state/refresh.service';
import { SubscriptionReload } from '../../reader/feeds/manage/subscription-reload.service';
import { BackupArchive, isOldFormatBackup, openBackupArchive } from './backup-archive';
import { CLIENT_CHECK_FAILED, clientCheckFailed, restoreErrorProblem } from './backup-problem';
import { BackupRestorePill } from './backup-restore-pill';
import { BackupRestoreRun, RestoreRunOutcome } from './backup-restore-run';
import { RestoreProgressComponent } from './restore-progress.component';
import { ButtonComponent } from '../../shared/button/button.component';
import { FileDropComponent } from '../../shared/file-drop/file-drop.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';

const CONFIRM_PHRASE = 'REPLACE';

/** Used only if the server's Content-Disposition header is missing or
 *  unparseable -- normal responses carry the app-slug/version/account/date
 *  name the backend builds (BackupFilenameModel). */
const FALLBACK_BACKUP_FILENAME = 'account-backup.zip';

@Component({
  selector: 'app-backup-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FileDropComponent,
    RestoreProgressComponent,
    SettingsGroupComponent,
    TranslocoPipe,
  ],
  templateUrl: './backup-section.component.html',
  styleUrl: './backup-section.component.scss',
})
export class BackupSectionComponent {
  private readonly api = inject(SettingsApi);
  private readonly subscriptionReload = inject(SubscriptionReload);
  private readonly refresh = inject(RefreshService);
  private readonly language = inject(LanguageService);
  private readonly transloco = inject(TranslocoService);
  private readonly restoreRun = inject(BackupRestoreRun);
  private readonly restorePill = inject(BackupRestorePill);
  private readonly destroyRef = inject(DestroyRef);

  readonly exporting = signal(false);
  readonly exportError = signal<Problem | null>(null);

  readonly safetyNetExporting = signal(false);
  readonly safetyNetError = signal<Problem | null>(null);

  readonly file = signal<File | null>(null);
  readonly previewing = signal(false);
  readonly preview = signal<RestorePreview | null>(null);
  readonly typed = signal('');
  private readonly fileError = signal<Problem | null>(null);

  readonly restoring = this.restoreRun.running;
  readonly failedOnce = this.restoreRun.failedAfterWipe;
  readonly result = computed<RestoreResult | null>(() => {
    const outcome = this.restoreRun.outcome();
    return outcome?.kind === 'completed' ? { loaded: outcome.loaded } : null;
  });
  readonly error = computed<Problem | null>(() => {
    const outcome = this.restoreRun.outcome();
    return outcome?.kind === 'stopped' ? outcome.problem : this.fileError();
  });
  readonly canContinue = this.restoreRun.canContinue;

  /** The archive `onFile()` verified and previewed -- `restore()` reads the
   *  same object so it never re-opens or re-verifies the zip. */
  private archive: BackupArchive | null = null;

  /** Bumped on every file pick so a slower open/preview of an earlier file is
   *  discarded and its archive closed, never applied over a later pick (#1073). */
  private openGeneration = 0;

  readonly canRestore = computed(
    () => this.typed() === CONFIRM_PHRASE && !!this.file() && !this.restoring(),
  );

  /** Banner texts, memoised like ai-section's `listFailure` and
   *  recommendation-settings-card's `failureMessage`: this component is not
   *  OnPush, so a template-called method would re-translate on every
   *  change-detection tick while a banner is up. */
  readonly exportErrorMessage = computed(() => this.messageFor(this.exportError()));
  readonly safetyNetErrorMessage = computed(() => this.messageFor(this.safetyNetError()));
  readonly errorMessage = computed(() => this.messageFor(this.error()));

  constructor() {
    this.restorePill.unfollow();
    this.destroyRef.onDestroy(() => this.leave());
  }

  private leave(): void {
    this.openGeneration++;
    if (this.restoring()) {
      this.restorePill.follow();
      return;
    }
    if (!this.canContinue()) this.restoreRun.reset();
    this.releaseArchive();
  }

  /** A body the web server refused as oversized never reaches the app, so it
   *  carries no translated detail of its own -- and it is the one failure here
   *  the user can act on, so it gets wording that names the upload limit
   *  instead of the generic fallback (#458). A client-side check failure
   *  carries no server detail either, so its `detail` holds the i18n key to
   *  translate instead of already-translated text. */
  private messageFor(problem: Problem | null): string | null {
    if (problem === null) return null;
    if (problem.type === REQUEST_TOO_LARGE) {
      return this.transloco.translate('settings.backup.tooLarge');
    }
    if (problem.type === CLIENT_CHECK_FAILED) {
      return this.transloco.translate(problem.detail ?? '');
    }

    return problem.detail || problem.title;
  }

  createdAt(iso: string): string {
    return formatLongDate(iso, this.language.lang());
  }

  downloadBackup(): void {
    this.exporting.set(true);
    this.exportError.set(null);
    this.api.downloadAccountBackup().subscribe({
      next: (response) => {
        this.exporting.set(false);
        if (!response.body) return;
        const filename = filenameFromContentDisposition(
          response.headers.get('Content-Disposition'),
          FALLBACK_BACKUP_FILENAME,
        );
        saveAs(response.body, filename);
      },
      error: async (error: HttpErrorResponse) => {
        const problem = await parseProblemAsync(error);
        this.exporting.set(false);
        this.exportError.set(problem);
      },
    });
  }

  exportSafetyNetOpml(): void {
    downloadOpmlExport(this.api, this.safetyNetExporting, this.safetyNetError);
  }

  onFile(file: File): void {
    // A restore in flight has already wiped or is mid-load; a new pick must not
    // reset the run and close the archive out from under it.
    if (this.restoring()) return;

    this.restoreRun.reset();
    this.releaseArchive();
    const generation = ++this.openGeneration;
    this.file.set(file);
    this.fileError.set(null);
    this.preview.set(null);

    if (isOldFormatBackup(file.name)) {
      this.fileError.set(clientCheckFailed('settings.backup.oldFormat'));
      return;
    }

    this.previewing.set(true);
    void this.openAndPreview(file, generation);
  }

  private async openAndPreview(file: File, generation: number): Promise<void> {
    try {
      const archive = await openBackupArchive(file);
      if (generation !== this.openGeneration) {
        void archive.close().catch(() => undefined);
        return;
      }
      this.archive = archive;
      const preview = await firstValueFrom(
        this.api
          .previewAccountRestore(await archive.foundation())
          .pipe(takeUntilDestroyed(this.destroyRef)),
      );
      if (generation !== this.openGeneration) return;
      this.previewing.set(false);
      this.preview.set(preview);
    } catch (error) {
      if (generation !== this.openGeneration) return;
      this.releaseArchive();
      this.previewing.set(false);
      this.preview.set(null);
      this.fileError.set(restoreErrorProblem(error));
    }
  }

  private releaseArchive(): void {
    void this.archive?.close().catch(() => undefined);
    this.archive = null;
  }

  restore(): void {
    const archive = this.archive;
    if (!archive || !this.canRestore()) return;
    void this.finishOnCompletion(this.restoreRun.run(archive));
  }

  continueRestore(): void {
    void this.finishOnCompletion(this.restoreRun.continue());
  }

  /** Runs to its end even when this page is gone: the subscriptions still have to reload. */
  private async finishOnCompletion(run: Promise<RestoreRunOutcome>): Promise<void> {
    const outcome = await run;
    if (outcome.kind !== 'completed') return;
    this.file.set(null);
    this.typed.set('');
    this.preview.set(null);
    this.releaseArchive();
    this.subscriptionReload.afterImport();
    this.refresh.run(() => this.subscriptionReload.afterImport(), { kind: 'neverFetched' });
  }
}
