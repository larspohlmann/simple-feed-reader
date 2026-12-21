import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SharingService } from '../../core/preferences/sharing.service';
import { ShareTargetLogoComponent } from '../../reader/article/share/share-target-logo/share-target-logo.component';
import { CONFIGURED_TARGETS } from '../../reader/article/share/share-targets';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';

@Component({
  selector: 'app-sharing-section',
  imports: [
    ErrorBannerComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    ShareTargetLogoComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  templateUrl: './sharing-section.component.html',
  styleUrl: './sharing-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SharingSectionComponent {
  protected readonly sharing = inject(SharingService);
  protected readonly targets = CONFIGURED_TARGETS;
}
