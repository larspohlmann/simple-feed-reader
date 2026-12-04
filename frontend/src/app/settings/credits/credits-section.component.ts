import { ChangeDetectionStrategy, Component } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { CREDIT_GROUPS } from './credits';

@Component({
  selector: 'app-credits-section',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    IconComponent,
    TranslocoPipe,
  ],
  templateUrl: './credits-section.component.html',
  styleUrl: './credits-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CreditsSectionComponent {
  readonly groups = CREDIT_GROUPS;
}
