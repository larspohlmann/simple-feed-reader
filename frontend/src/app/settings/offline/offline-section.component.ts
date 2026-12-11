import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { pluralKey } from '../../core/i18n/plural-key';
import { ImageDownload } from '../../offline/images/image-download.service';
import { OfflineImagesSetting } from '../../offline/images/offline-images-setting.service';
import { OfflineLibrary } from '../../offline/library/offline-library.service';
import { ConnectivityService } from '../../offline/connectivity.service';
import { OFFLINE_AFTER_CHOICES } from '../../offline/offline-after';
import {
  BYTES_PER_MEGABYTE,
  IMAGE_CAP_CHOICES,
  ImageCapChoice,
  OFFLINE_MODES,
  OfflineSettings,
} from '../../offline/offline-settings.service';
import { OfflineSync } from '../../offline/sync/offline-sync.service';
import { formatLongDateTime } from '../../reader/format';
import { ButtonComponent } from '../../shared/button/button.component';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { WarningBoxComponent } from '../../shared/warning-box/warning-box.component';
import {
  OfflineExplanationComponent,
  TAILSCALE_HTTPS_GUIDE,
} from './offline-explanation.component';

const MEGABYTES_PER_GIGABYTE = 1000;
const WHOLE_NUMBER_FROM = 10;
const FULL_SHARE = 100;

@Component({
  selector: 'app-offline-section',
  imports: [
    ButtonComponent,
    OfflineExplanationComponent,
    SegmentedChoiceComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    ToggleComponent,
    TranslocoPipe,
    WarningBoxComponent,
  ],
  templateUrl: './offline-section.component.html',
  styleUrl: './offline-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OfflineSectionComponent {
  readonly imagesSetting = inject(OfflineImagesSetting);
  readonly library = inject(OfflineLibrary);
  readonly imageDownload = inject(ImageDownload);
  readonly sync = inject(OfflineSync);
  readonly settings = inject(OfflineSettings);
  private readonly connectivity = inject(ConnectivityService);
  private readonly confirm = inject(ConfirmService);
  private readonly i18n = inject(TranslocoService);

  readonly modes = OFFLINE_MODES;
  readonly imageCaps = IMAGE_CAP_CHOICES;
  readonly offlineAfters = OFFLINE_AFTER_CHOICES;
  readonly tailscaleGuide = TAILSCALE_HTTPS_GUIDE;
  readonly insecure = !window.isSecureContext;

  readonly storingUnused = computed(() => this.settings.mode() === 'off');
  readonly switchingUnused = computed(() => this.settings.mode() !== 'automatic');
  readonly unusedNoteId = 'offline-unused';
  readonly storingUnusedNote = computed(() => (this.storingUnused() ? this.unusedNoteId : null));
  readonly switchingUnusedNote = computed(() =>
    this.switchingUnused() ? this.unusedNoteId : null,
  );
  readonly disabledImageCaps = computed(() => (this.storingUnused() ? this.imageCaps : []));
  readonly disabledOfflineAfters = computed(() =>
    this.switchingUnused() ? this.offlineAfters : [],
  );
  readonly syncBlocked = computed(
    () => this.switchingUnused() || this.sync.running() || this.connectivity.unreachable(),
  );

  readonly lastSync = computed(() => {
    const time = this.sync.lastSyncAt();
    return time === null
      ? null
      : formatLongDateTime(new Date(time).toISOString(), this.i18n.getActiveLang());
  });

  private readonly quotaBytes = signal<number | null>(null);
  readonly quota = computed(() => {
    const bytes = this.quotaBytes();
    return bytes === null ? null : this.formatSize(bytes);
  });

  readonly articlesKey = computed(() =>
    pluralKey('settings.offline.articles', this.library.stats().items),
  );

  readonly withImagesKey = computed(() =>
    pluralKey('settings.offline.withImages', this.library.stats().itemsWithImages),
  );

  readonly usedSize = computed(() => this.formatSize(this.library.stats().imageBytes));
  readonly capSize = computed(() => this.formatSize(this.settings.imageCapBytes()));
  readonly imageShare = computed(() =>
    Math.min(
      FULL_SHARE,
      (this.library.stats().imageBytes / this.settings.imageCapBytes()) * FULL_SHARE,
    ),
  );

  readonly downloadingKey = computed(() =>
    pluralKey('settings.offline.downloading', this.imageDownload.pendingImages()),
  );

  constructor() {
    void this.library.ensureOpen();
    void this.readQuota();
  }

  setImagesEnabled(enabled: boolean): void {
    this.imagesSetting.setEnabled(enabled);
    if (enabled) this.sync.requestPass();
  }

  pickImageCap(choice: ImageCapChoice): void {
    const previousBytes = this.settings.imageCapBytes();
    this.settings.setImageCap(choice);
    const capBytes = this.settings.imageCapBytes();
    if (capBytes < previousBytes) void this.sync.shrinkImagesTo(capBytes);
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

  private async readQuota(): Promise<void> {
    if (typeof navigator.storage?.estimate !== 'function') return;
    const { quota } = await navigator.storage.estimate().catch(() => ({ quota: undefined }));
    if (quota !== undefined) this.quotaBytes.set(quota);
  }

  private formatSize(bytes: number): string {
    const megabytes = bytes / BYTES_PER_MEGABYTE;
    return megabytes < MEGABYTES_PER_GIGABYTE
      ? `${this.formatAmount(megabytes)} MB`
      : `${this.formatAmount(megabytes / MEGABYTES_PER_GIGABYTE)} GB`;
  }

  private formatAmount(amount: number): string {
    return new Intl.NumberFormat(this.i18n.getActiveLang(), {
      maximumFractionDigits: amount < WHOLE_NUMBER_FROM ? 1 : 0,
    }).format(amount);
  }
}
