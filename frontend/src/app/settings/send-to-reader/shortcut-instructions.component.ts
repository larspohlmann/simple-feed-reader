import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { CopyConfirmation } from '../../shared/toast/copy-confirmation.service';
import { SEND_TARGETS } from './send-targets';

@Component({
  selector: 'app-shortcut-instructions',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ButtonComponent,
    DisclosureComponent,
    IconComponent,
    TranslocoPipe,
  ],
  templateUrl: './shortcut-instructions.component.html',
  styleUrl: './shortcut-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ShortcutInstructionsComponent {
  private readonly copyConfirmation = inject(CopyConfirmation);

  private readonly baseUri = inject(DOCUMENT).baseURI;
  protected readonly steps = [
    'settings.sendToReader.shortcut.name',
    'settings.sendToReader.shortcut.encode',
    'settings.sendToReader.shortcut.details',
    'settings.sendToReader.shortcut.input',
    'settings.sendToReader.shortcut.encodeInput',
    'settings.sendToReader.shortcut.text',
    'settings.sendToReader.shortcut.open',
    'settings.sendToReader.shortcut.use',
  ] as const;
  protected readonly screenshots = [
    { id: 'rename', step: 1 },
    { id: 'details', step: 3 },
    { id: 'input', step: 4 },
    { id: 'variable', step: 5 },
    { id: 'text', step: 6 },
    { id: 'complete', step: 7 },
    { id: 'share-sheet', step: 8 },
  ].map((shot) => ({
    ...shot,
    src: `send-to-reader/shortcut-${shot.id}.webp`,
    altKey: `settings.sendToReader.shortcut.screenshot.${shot.id}`,
  }));
  private readonly icons = { open: 'article', subscribe: 'rss_feed' } as const;
  protected readonly shortcuts = SEND_TARGETS.map((target) => ({
    ...target,
    icon: this.icons[target.id],
    address: target.buildAddress(this.baseUri),
  }));

  protected copy(address: string): void {
    this.copyConfirmation.copy(address, {
      copied: 'settings.sendToReader.copied',
      failed: 'settings.sendToReader.copyFailed',
    });
  }
}
