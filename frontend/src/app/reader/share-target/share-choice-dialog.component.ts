import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { OverlayPanelComponent } from '../../shared/overlay-panel/overlay-panel.component';
import type { ShareChoice } from '../shell/share-request.service';

export interface ShareChoiceDialogData {
  readonly url: string;
}

@Component({
  selector: 'app-share-choice-dialog',
  imports: [ButtonComponent, OverlayPanelComponent, TranslocoPipe],
  templateUrl: './share-choice-dialog.component.html',
  styleUrl: './share-choice-dialog.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ShareChoiceDialogComponent {
  protected readonly ref = inject<DialogRef<ShareChoice>>(DialogRef);
  protected readonly url = inject<ShareChoiceDialogData>(DIALOG_DATA).url;
}
