import {
  Component,
  DestroyRef,
  ElementRef,
  inject,
  signal,
  viewChild,
  ChangeDetectionStrategy,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Observable, from, tap } from 'rxjs';
import { canReadClipboard, readClipboardText } from '../../core/clipboard-text';
import { Problem, fieldProblemMessage } from '../../core/problem';
import { ButtonComponent } from '../../shared/button/button.component';
import { FieldComponent } from '../../shared/field/field.component';
import { OverlayPanelComponent } from '../../shared/overlay-panel/overlay-panel.component';
import { LayoutService } from '../layout.service';

export interface OpenUrlDialogData {
  /** Passed in because a CDK dialog cannot inject what the reader shell provides. Errors with a `Problem`. */
  readonly open: (url: string) => Observable<void>;
}

@Component({
  selector: 'app-open-url-dialog',
  imports: [
    A11yModule,
    ButtonComponent,
    FieldComponent,
    OverlayPanelComponent,
    ReactiveFormsModule,
    TranslocoPipe,
  ],
  templateUrl: './open-url-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './open-url-dialog.component.scss',
})
export class OpenUrlDialogComponent {
  protected readonly ref = inject<DialogRef<void>>(DialogRef);
  private readonly data = inject<OpenUrlDialogData>(DIALOG_DATA);
  private readonly i18n = inject(TranslocoService);
  private readonly screen = inject(LayoutService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly addressField = viewChild.required<ElementRef<HTMLInputElement>>('addressField');

  protected readonly form = inject(NonNullableFormBuilder).group({
    url: ['', [Validators.required, Validators.pattern(/\S/)]],
  });
  protected readonly busy = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly canPaste = canReadClipboard();

  constructor() {
    this.form.controls.url.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.error.set(null));
  }

  protected openEntered(): void {
    if (this.form.invalid || this.busy()) return;
    this.start();
    this.open(this.form.getRawValue().url.trim());
  }

  protected pasteAndOpen(): void {
    if (this.busy()) return;
    this.start();
    from(readClipboardText())
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (text) => this.openPasted(text.trim()),
        error: () => this.fail(this.i18n.translate('dialog.openUrl.clipboardRefused')),
      });
  }

  private openPasted(text: string): void {
    if (!/^\S+$/.test(text)) {
      this.fail(this.i18n.translate('dialog.openUrl.clipboardNoUrl'));
      return;
    }
    this.form.setValue({ url: text });
    this.open(text);
  }

  private open(url: string): void {
    this.data
      .open(url)
      .pipe(
        // Ahead of takeUntilDestroyed, whose own completion would close the dialog a second time.
        tap({ complete: () => this.ref.close() }),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        error: (problem: Problem) => this.fail(fieldProblemMessage(problem, 'url')),
      });
  }

  private start(): void {
    this.busy.set(true);
    this.error.set(null);
  }

  private fail(message: string): void {
    this.busy.set(false);
    this.error.set(message);
    this.returnFocus();
  }

  /** The pressed button lost the focus when it was disabled. On touch, focus would open the keyboard. */
  private returnFocus(): void {
    if (this.screen.isCoarse()) return;
    this.addressField().nativeElement.focus();
  }
}
