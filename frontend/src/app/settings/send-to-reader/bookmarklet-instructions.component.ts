import { Clipboard } from '@angular/cdk/clipboard';
import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { buildBookmarkletCode } from './bookmarklet-code';
import { BookmarkletHrefDirective } from './bookmarklet-href.directive';
import { SEND_TARGETS } from './send-targets';

@Component({
  selector: 'app-bookmarklet-instructions',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ButtonComponent,
    IconComponent,
    BookmarkletHrefDirective,
    TranslocoPipe,
  ],
  templateUrl: './bookmarklet-instructions.component.html',
  styleUrl: './bookmarklet-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookmarkletInstructionsComponent {
  private readonly clipboard = inject(Clipboard);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);

  private readonly baseUri = inject(DOCUMENT).baseURI;
  private readonly icons = { open: 'bookmark_add', subscribe: 'rss_feed' } as const;
  protected readonly bookmarklets = SEND_TARGETS.map((target) => ({
    ...target,
    icon: this.icons[target.id],
    code: buildBookmarkletCode(target.buildAddress(this.baseUri)),
  }));

  protected copy(code: string): void {
    const key = this.clipboard.copy(code)
      ? 'settings.bookmarklet.copied'
      : 'settings.bookmarklet.copyFailed';
    this.toast.show({ message: this.i18n.translate(key), durationMs: CONFIRMATION_DURATION_MS });
  }

  protected explainDrag(event: MouseEvent): void {
    event.preventDefault();
    this.toast.show({
      message: this.i18n.translate('settings.bookmarklet.dragHint'),
      durationMs: CONFIRMATION_DURATION_MS,
    });
  }
}
