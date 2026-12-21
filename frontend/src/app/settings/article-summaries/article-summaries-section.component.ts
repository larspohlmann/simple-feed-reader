import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { AiConnectionNoticeComponent } from '../ai/ai-connection-notice/ai-connection-notice.component';
import { AiSettingsService } from '../ai/ai-settings.service';
import { SummariesSectionComponent } from '../summaries/summaries-section.component';

@Component({
  selector: 'app-article-summaries-section',
  imports: [
    AiConnectionNoticeComponent,
    SettingsStackComponent,
    SummariesSectionComponent,
    TranslocoPipe,
  ],
  providers: [AiSettingsService],
  templateUrl: './article-summaries-section.component.html',
  styleUrl: './article-summaries-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ArticleSummariesSectionComponent {
  readonly ai = inject(AiSettingsService);

  constructor() {
    this.ai.load();
  }
}
