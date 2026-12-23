import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { IllustratedStep, IllustratedStepsComponent } from './illustrated-steps.component';
import { PillDirective } from '../../shared/pill/pill.directive';

const PHONE_SCREEN = { width: 360, height: 808 } as const;

@Component({
  selector: 'app-android-share-instructions',
  imports: [
    SettingsGroupComponent,
    DisclosureComponent,
    IllustratedStepsComponent,
    PillDirective,
    TranslocoPipe,
  ],
  templateUrl: './android-share-instructions.component.html',
  styleUrl: './android-share-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AndroidShareInstructionsComponent {
  readonly deviceKey = input('');
  readonly marksExperimental = input(true);

  protected readonly steps: readonly IllustratedStep[] = [
    { id: 'install', ...PHONE_SCREEN },
    { id: 'install-choice', ...PHONE_SCREEN },
    { id: 'install-confirm', ...PHONE_SCREEN },
    { id: 'share', ...PHONE_SCREEN },
    { id: 'pick', ...PHONE_SCREEN },
    { id: 'choose', width: 360, height: 247 },
  ].map(({ id, width, height }) => ({
    textKey: `settings.sendToReader.android.step.${id}`,
    altKey: `settings.sendToReader.android.screenshot.${id}`,
    image: `android-${id}`,
    width,
    height,
  }));
}
