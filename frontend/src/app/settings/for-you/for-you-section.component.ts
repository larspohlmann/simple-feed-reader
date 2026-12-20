import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { AiFailureText } from '../ai/ai-failure-text';
import { AiSettingsService } from '../ai/ai-settings.service';
import { ProfileSectionComponent } from '../profile/profile-section.component';
import { RecommendationDebugLogComponent } from '../recommendations/recommendation-debug-log.component';
import { RecommendationRunHistoryComponent } from '../recommendations/recommendation-run-history.component';
import { RecommendationSettingsCardComponent } from '../recommendations/recommendation-settings-card.component';

@Component({
  selector: 'app-for-you-section',
  imports: [
    DisclosureComponent,
    ErrorBannerComponent,
    ProfileSectionComponent,
    RecommendationDebugLogComponent,
    RecommendationRunHistoryComponent,
    RecommendationSettingsCardComponent,
    RouterLink,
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
  private readonly failureText = inject(AiFailureText);
  readonly loadFailure = computed(() => this.failureText.forAction(this.ai.failure(), 'load'));

  constructor() {
    this.ai.load();
  }
}
