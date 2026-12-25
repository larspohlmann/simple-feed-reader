import { HttpErrorResponse } from '@angular/common/http';
import {
  Component,
  DestroyRef,
  ElementRef,
  afterRenderEffect,
  computed,
  effect,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { filenameFromContentDisposition, saveAs } from '../../core/download/save-as';
import { Problem, parseProblemAsync, problemText } from '../../core/problem';
import { EpubExportsApi } from './epub-exports-api';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { inputValue } from '../../shared/input-value';
import { OverlayPanelComponent } from '../../shared/overlay-panel/overlay-panel.component';
import { ListOrderService } from '../list/list-order.service';
import { labelledSelection } from '../query/query';
import {
  DownloadExportFormat,
  EPUB_AGE_CHOICES,
  EPUB_COUNT_CHOICES,
  EPUB_DEFAULT_LIMITS,
  EXPORT_FORMATS,
  ExportFormat,
  ExportTarget,
} from './export-formats';
import { IconComponent } from '../../shared/icon/icon.component';
import { ExportApi } from './export.api';

@Component({
  selector: 'app-export-dialog',
  imports: [
    A11yModule,
    ButtonComponent,
    ErrorBannerComponent,
    FormsModule,
    IconComponent,
    OverlayPanelComponent,
    RouterLink,
    TranslocoPipe,
  ],
  templateUrl: './export-dialog.component.html',
  styleUrl: './export-dialog.component.scss',
})
export class ExportDialogComponent {
  readonly ref = inject<DialogRef<void>>(DialogRef);
  protected readonly target = inject<ExportTarget>(DIALOG_DATA);
  private readonly api = inject(ExportApi);
  private readonly epubExports = inject(EpubExportsApi);
  private readonly listOrder = inject(ListOrderService);
  private readonly i18n = inject(TranslocoService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly queuedMessage = viewChild<ElementRef<HTMLElement>>('queuedMessage');
  private readonly submitButton = viewChild<ButtonComponent>('submitButton');

  protected readonly formats = EXPORT_FORMATS;
  protected readonly ageChoices = EPUB_AGE_CHOICES;
  protected readonly countChoices = EPUB_COUNT_CHOICES;
  protected readonly chosen = signal<ExportFormat>(EXPORT_FORMATS[0]);
  protected readonly limits = signal(EPUB_DEFAULT_LIMITS);
  protected readonly submitting = signal(false);
  protected readonly queued = signal(false);
  protected readonly problem = signal<Problem | null>(null);
  protected readonly problemMessage = computed(() => {
    const problem = this.problem();
    return problem === null ? null : problemText(problem, this.i18n);
  });

  constructor() {
    // The focused button is gone by now; focusing the message is what gets it read out.
    effect(() => this.queuedMessage()?.nativeElement.focus());
    afterRenderEffect(() => {
      if (this.problem() !== null) this.submitButton()?.focus();
    });
  }

  submit(): void {
    if (this.submitting() || this.queued()) return;
    this.submitting.set(true);
    this.problem.set(null);
    const format = this.chosen();
    if (format.delivery === 'queue') {
      this.queueBook();
    } else {
      this.download(format);
    }
  }

  protected choose(format: ExportFormat): void {
    this.chosen.set(format);
    this.problem.set(null);
  }

  protected chooseAge(event: Event): void {
    const value = inputValue(event);
    const choice = EPUB_AGE_CHOICES.find((age) => String(age.value) === value)!;
    this.limits.update((limits) => ({ ...limits, maxAgeDays: choice.value }));
    this.problem.set(null);
  }

  protected chooseCount(event: Event): void {
    const value = inputValue(event);
    const maxArticles = EPUB_COUNT_CHOICES.find((count) => String(count) === value)!;
    this.limits.update((limits) => ({ ...limits, maxArticles }));
    this.problem.set(null);
  }

  private queueBook(): void {
    this.epubExports
      .queue(this.target, this.limits())
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: () => this.queued.set(true),
        error: (error: HttpErrorResponse) => this.showProblem(error),
      });
  }

  private download(format: DownloadExportFormat): void {
    const order = this.listOrder.orderFor(
      labelledSelection(this.target.collection, this.target.label),
    );
    this.api
      .download(format, this.target, order)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (response) =>
          this.finish(format, response.body, response.headers.get('Content-Disposition')),
        error: (error: HttpErrorResponse) => this.showProblem(error),
      });
  }

  private async showProblem(error: HttpErrorResponse): Promise<void> {
    const problem = await parseProblemAsync(error);
    this.submitting.set(false);
    this.problem.set(problem);
  }

  private finish(
    format: DownloadExportFormat,
    body: Blob | null,
    disposition: string | null,
  ): void {
    if (body !== null) {
      saveAs(body, filenameFromContentDisposition(disposition, format.fallbackFilename));
    }
    this.ref.close();
  }
}
