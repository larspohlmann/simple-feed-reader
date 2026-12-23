import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { CopyConfirmation } from '../../shared/toast/copy-confirmation.service';
import { IllustratedStep, IllustratedStepsComponent } from './illustrated-steps.component';
import { buildShareAddress } from '../../reader/share-target/share-address';
import { PillDirective } from '../../shared/pill/pill.directive';

@Component({
  selector: 'app-shortcut-instructions',
  imports: [
    SettingsGroupComponent,
    DisclosureComponent,
    SettingsRowComponent,
    ButtonComponent,
    IconComponent,
    IllustratedStepsComponent,
    PillDirective,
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
  protected readonly address = buildShareAddress(inject(DOCUMENT).baseURI);

  protected copy(): void {
    this.copyConfirmation.copy(this.address, {
      copied: 'settings.sendToReader.copied',
      failed: 'settings.sendToReader.copyFailed',
    });
  }
}
