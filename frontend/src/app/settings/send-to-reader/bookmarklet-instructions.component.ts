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
import { buildBookmarkletCode, buildOpenAddress, buildSubscribeAddress } from './bookmarklet-code';
import { BookmarkletHrefDirective } from './bookmarklet-href.directive';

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
  protected readonly bookmarklets = [
    {
      id: 'open',
      icon: 'bookmark_add',
      groupKey: 'settings.bookmarklet.openGroup',
      nameKey: 'settings.bookmarklet.linkName',
      code: buildBookmarkletCode(buildOpenAddress(this.baseUri)),
    },
    {
      id: 'subscribe',
      icon: 'rss_feed',
      groupKey: 'settings.bookmarklet.subscribeGroup',
      nameKey: 'settings.bookmarklet.subscribeLinkName',
      code: buildBookmarkletCode(buildSubscribeAddress(this.baseUri)),
    },
  ] as const;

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
