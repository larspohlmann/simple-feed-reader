import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { CopyConfirmation } from '../../shared/toast/copy-confirmation.service';
import { IllustratedStep, IllustratedStepsComponent } from './illustrated-steps.component';
import { SEND_TARGETS } from './send-targets';

@Component({
  selector: 'app-shortcut-instructions',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ButtonComponent,
    IconComponent,
    IllustratedStepsComponent,
    TranslocoPipe,
  ],
  templateUrl: './shortcut-instructions.component.html',
  styleUrl: './shortcut-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ShortcutInstructionsComponent {
  readonly deviceKey = input('');
  readonly marksExperimental = input(true);

  private readonly copyConfirmation = inject(CopyConfirmation);

  private readonly baseUri = inject(DOCUMENT).baseURI;
  protected readonly steps: readonly IllustratedStep[] = [
    'rename',
    'name',
    'encode',
    'details',
    'input',
    'variable',
    'text',
    'open',
    'share',
    'pick',
  ].map((id) => ({
    textKey: `settings.sendToReader.shortcut.step.${id}`,
    altKey: `settings.sendToReader.shortcut.screenshot.${id}`,
    image: `shortcut-${id}`,
    width: 360,
    height: 783,
  }));
  protected readonly shortcuts = SEND_TARGETS.map((target) => ({
    ...target,
    address: target.buildAddress(this.baseUri),
  }));

  protected copy(address: string): void {
    this.copyConfirmation.copy(address, {
      copied: 'settings.sendToReader.copied',
      failed: 'settings.sendToReader.copyFailed',
    });
  }
}
