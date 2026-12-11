import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { pluralKey } from '../../core/i18n/plural-key';
import { ImageDownload } from '../../offline/images/image-download.service';
import { OfflineImagesSetting } from '../../offline/images/offline-images-setting.service';
import { OfflineLibrary } from '../../offline/library/offline-library.service';
import { OfflineSettings } from '../../offline/offline-settings.service';
import { OfflineSync } from '../../offline/sync/offline-sync.service';
import { ButtonComponent } from '../../shared/button/button.component';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';

const BYTES_PER_MEGABYTE = 1024 * 1024;
const WHOLE_NUMBER_FROM_MEGABYTES = 10;

@Component({
  selector: 'app-offline-section',
  imports: [
    ButtonComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  templateUrl: './offline-section.component.html',
  styleUrl: './offline-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OfflineSectionComponent {
  readonly imagesSetting = inject(OfflineImagesSetting);
  readonly library = inject(OfflineLibrary);
  readonly imageDownload = inject(ImageDownload);
  private readonly sync = inject(OfflineSync);
  private readonly settings = inject(OfflineSettings);
  private readonly confirm = inject(ConfirmService);
  private readonly i18n = inject(TranslocoService);

  readonly statusParams = computed(() => {
    const stats = this.library.stats();
    return {
      items: stats.items,
      withImages: stats.itemsWithImages,
      used: this.formatMegabytes(stats.imageBytes),
      cap: this.formatMegabytes(this.settings.imageCapBytes()),
    };
  });

  readonly statusKey = computed(() =>
    pluralKey('settings.offline.status', this.library.stats().items),
  );

  readonly downloadingKey = computed(() =>
    pluralKey('settings.offline.downloading', this.imageDownload.pendingImages()),
  );

  setImagesEnabled(enabled: boolean): void {
    this.imagesSetting.setEnabled(enabled);
    if (enabled) this.sync.requestPass();
  }

  confirmThenDelete(): void {
    const data: ConfirmData = {
      title: this.i18n.translate('settings.offline.deleteTitle'),
      message: this.i18n.translate('settings.offline.deleteMessage'),
      confirmLabel: this.i18n.translate('settings.offline.delete'),
      danger: true,
    };
    this.confirm.confirmThen(data, () => void this.deleteCopies());
  }

  private async deleteCopies(): Promise<void> {
    await this.library.wipe();
    this.sync.requestPass();
  }

  private formatMegabytes(bytes: number): string {
    const megabytes = bytes / BYTES_PER_MEGABYTE;
    const digits = megabytes < WHOLE_NUMBER_FROM_MEGABYTES ? 1 : 0;
    const number = new Intl.NumberFormat(this.i18n.getActiveLang(), {
      minimumFractionDigits: digits,
      maximumFractionDigits: digits,
    }).format(megabytes);
    return `${number} MB`;
  }
}
