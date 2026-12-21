import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { AiConnectionNoticeComponent } from '../ai/ai-connection-notice/ai-connection-notice.component';
import { AiSettingsService } from '../ai/ai-settings.service';
import { ProfileSectionComponent } from '../profile/profile-section.component';
import { RecommendationSettingsCardComponent } from '../recommendations/recommendation-settings-card.component';

@Component({
  selector: 'app-for-you-section',
  imports: [
    AiConnectionNoticeComponent,
    DisclosureComponent,
    ProfileSectionComponent,
    RecommendationSettingsCardComponent,
    SettingsGroupComponent,
    SettingsStackComponent,
    TranslocoPipe,
  ],
  providers: [AiSettingsService],
  templateUrl: './for-you-section.component.html',
  styleUrl: './for-you-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ForYouSectionComponent {
  readonly ai = inject(AiSettingsService);

  constructor() {
    this.ai.load();
  }
}
