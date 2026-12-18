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
import { buildOpenAddress, buildSubscribeAddress } from './bookmarklet-code';

@Component({
  selector: 'app-shortcut-instructions',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ButtonComponent,
    IconComponent,
    TranslocoPipe,
  ],
  templateUrl: './shortcut-instructions.component.html',
  styleUrl: './shortcut-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ShortcutInstructionsComponent {
  private readonly clipboard = inject(Clipboard);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);

  private readonly baseUri = inject(DOCUMENT).baseURI;
  protected readonly steps = [
    'settings.sendToReader.shortcut.create',
    'settings.sendToReader.shortcut.shareSheet',
    'settings.sendToReader.shortcut.encode',
    'settings.sendToReader.shortcut.text',
    'settings.sendToReader.shortcut.open',
  ] as const;
  protected readonly shortcuts = [
    {
      id: 'open',
      icon: 'article',
      groupKey: 'settings.bookmarklet.openGroup',
      nameKey: 'settings.bookmarklet.linkName',
      address: buildOpenAddress(this.baseUri),
    },
    {
      id: 'subscribe',
      icon: 'rss_feed',
      groupKey: 'settings.bookmarklet.subscribeGroup',
      nameKey: 'settings.bookmarklet.subscribeLinkName',
      address: buildSubscribeAddress(this.baseUri),
    },
  ] as const;

  protected copy(address: string): void {
    const key = this.clipboard.copy(address)
      ? 'settings.sendToReader.copied'
      : 'settings.sendToReader.copyFailed';
    this.toast.show({ message: this.i18n.translate(key), durationMs: CONFIRMATION_DURATION_MS });
  }
}
