import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../../shared/button/button.component';
import { OverlayPanelComponent } from '../../../shared/overlay-panel/overlay-panel.component';
import { RuleDto } from '../rules-api';

export interface RuleDialogData {
  /** Null for a new rule. */
  readonly rule: RuleDto | null;
}

/** What the dialog changed on the server; it closes without one when it changed nothing. */
export type RuleDialogResult =
  | { readonly type: 'saved'; readonly rule: RuleDto }
  | { readonly type: 'removed'; readonly ruleId: number };

@Component({
  selector: 'app-rule-dialog',
  imports: [A11yModule, ButtonComponent, OverlayPanelComponent, TranslocoPipe],
  templateUrl: './rule-dialog.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RuleDialogComponent {
  private readonly ref = inject<DialogRef<RuleDialogResult>>(DialogRef);
  protected readonly data = inject<RuleDialogData>(DIALOG_DATA);

  protected cancel(): void {
    this.ref.close();
  }
}
