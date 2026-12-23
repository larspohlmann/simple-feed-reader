import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { CopyConfirmation } from '../../shared/toast/copy-confirmation.service';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { buildShareAddress } from '../../reader/share-target/share-address';
import { buildBookmarkletCode } from './bookmarklet-code';
import { BookmarkletHrefDirective } from './bookmarklet-href.directive';
import { PillDirective } from '../../shared/pill/pill.directive';

@Component({
  selector: 'app-bookmarklet-instructions',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ButtonComponent,
    IconComponent,
    BookmarkletHrefDirective,
    PillDirective,
    TranslocoPipe,
  ],
  templateUrl: './bookmarklet-instructions.component.html',
  styleUrl: './bookmarklet-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookmarkletInstructionsComponent {
  private readonly copyConfirmation = inject(CopyConfirmation);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);

  protected readonly code = buildBookmarkletCode(buildShareAddress(inject(DOCUMENT).baseURI));

  protected copy(): void {
    this.copyConfirmation.copy(this.code, {
      copied: 'settings.bookmarklet.copied',
      failed: 'settings.bookmarklet.copyFailed',
    });
  }

  protected explainDrag(event: MouseEvent): void {
    event.preventDefault();
    this.toast.show({
      message: this.i18n.translate('settings.bookmarklet.dragHint'),
      durationMs: CONFIRMATION_DURATION_MS,
    });
  }
}
