import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { TranslocoPipe } from '@jsverse/transloco';
import { parseProblem } from '../../core/problem';
import { ButtonComponent } from '../../shared/button/button.component';
import { ColorFieldComponent } from '../../shared/color-field/color-field.component';
import { FieldComponent } from '../../shared/field/field.component';
import { IconPickerComponent } from '../../shared/icon-picker/icon-picker.component';
import { OverlayPanelComponent } from '../../shared/overlay-panel/overlay-panel.component';
import { LABEL_NAME_MAX, LabelPill } from './labels.models';
import { LabelsStore } from './labels.store';

export interface EditLabelDialogData {
  label: LabelPill;
}

@Component({
  selector: 'app-edit-label-dialog',
  imports: [
    A11yModule,
    ButtonComponent,
    ColorFieldComponent,
    FieldComponent,
    IconPickerComponent,
    OverlayPanelComponent,
    ReactiveFormsModule,
    TranslocoPipe,
  ],
  templateUrl: './edit-label-dialog.component.html',
  styleUrl: './edit-label-dialog.component.scss',
})
export class EditLabelDialogComponent {
  readonly ref = inject<DialogRef<void>>(DialogRef);
  private readonly label = inject<EditLabelDialogData>(DIALOG_DATA).label;
  private readonly labels = inject(LabelsStore);

  readonly form = inject(NonNullableFormBuilder).group({
    name: [
      this.label.name,
      [Validators.required, Validators.pattern(/\S/), Validators.maxLength(LABEL_NAME_MAX)],
    ],
  });
  readonly color = signal<string | null>(this.label.color);
  readonly icon = signal<string | null>(this.label.icon);
  readonly saving = signal(false);
  readonly error = signal<string | null>(null);
  protected readonly nameMax = LABEL_NAME_MAX;

  save(): void {
    if (this.form.invalid || this.saving()) return;
    this.saving.set(true);
    this.error.set(null);
    const change = {
      name: this.form.getRawValue().name.trim(),
      color: this.color(),
      icon: this.icon(),
    };
    this.labels.edit(this.label.id, change).subscribe({
      complete: () => this.ref.close(),
      error: (failure: HttpErrorResponse) => {
        this.saving.set(false);
        const problem = parseProblem(failure);
        this.error.set(problem.errors?.['name']?.[0] ?? problem.detail ?? problem.title);
      },
    });
  }
}
