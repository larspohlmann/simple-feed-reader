import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { AiConnectionNoticeComponent } from '../ai/ai-connection-notice/ai-connection-notice.component';
import { AiSettingsService } from '../ai/ai-settings.service';
import { StoriesSectionComponent } from '../stories/stories-section.component';

@Component({
  selector: 'app-trending-section',
  imports: [
    AiConnectionNoticeComponent,
    ErrorBannerComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    StoriesSectionComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  providers: [AiSettingsService],
  templateUrl: './trending-section.component.html',
  styleUrl: './trending-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TrendingSectionComponent {
  readonly ai = inject(AiSettingsService);
  readonly preferences = inject(PreferencesService);

  constructor() {
    this.ai.load();
  }
}
