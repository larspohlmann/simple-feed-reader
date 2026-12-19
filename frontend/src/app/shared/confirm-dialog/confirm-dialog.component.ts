import { Component, computed, inject, signal, ChangeDetectionStrategy } from '@angular/core';
import { A11yModule } from '@angular/cdk/a11y';
import { DialogRef, DIALOG_DATA } from '@angular/cdk/dialog';
import { FormsModule } from '@angular/forms';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../button/button.component';
import { OverlayPanelComponent } from '../overlay-panel/overlay-panel.component';

export type ConfirmOutcome = 'cancelled' | 'confirmed' | 'confirmedChecked';

export interface ConfirmData {
  title: string;
  message: string;
  note?: string;
  confirmLabel: string;
  danger?: boolean;
  /**
   * When set, the user must type this exact string before the confirm button
   * enables. For deletions that take content with them and cannot be undone —
   * a single click is too cheap for that.
   */
  requireText?: string;
  checkbox?: { label?: string; checked: boolean };
}

@Component({
  selector: 'app-confirm-dialog',
  imports: [A11yModule, FormsModule, TranslocoPipe, ButtonComponent, OverlayPanelComponent],
  templateUrl: './confirm-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './confirm-dialog.component.scss',
})
export class ConfirmDialogComponent {
  readonly ref = inject<DialogRef<ConfirmOutcome>>(DialogRef);
  readonly data = inject<ConfirmData>(DIALOG_DATA);

  readonly typed = signal('');
  readonly ticked = signal(this.data.checkbox?.checked ?? false);

  readonly canConfirm = computed(
    () => !this.data.requireText || this.typed() === this.data.requireText,
  );

  confirm(): void {
    this.ref.close(this.ticked() ? 'confirmedChecked' : 'confirmed');
  }
}
