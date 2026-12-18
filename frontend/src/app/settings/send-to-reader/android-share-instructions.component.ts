import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';

@Component({
  selector: 'app-android-share-instructions',
  imports: [SettingsStackComponent, SettingsGroupComponent, TranslocoPipe],
  templateUrl: './android-share-instructions.component.html',
  styleUrl: './android-share-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AndroidShareInstructionsComponent {
  readonly deviceKey = input('');
  readonly marksExperimental = input(true);
}
