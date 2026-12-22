import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { connectionLabel } from '../../connection-choice';
import { AiFailureText } from '../ai-failure-text';
import { AiSettingsService } from '../ai-settings.service';
import { connectionSetup } from '../connection-setup';

@Component({
  selector: 'app-ai-connection-notice',
  imports: [ErrorBannerComponent, RouterLink, TranslocoPipe],
  templateUrl: './ai-connection-notice.component.html',
  styleUrl: './ai-connection-notice.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AiConnectionNoticeComponent {
  readonly needs = input('');
  readonly ai = inject(AiSettingsService);
  private readonly failureText = inject(AiFailureText);
  readonly loadFailure = computed(() => this.failureText.forAction(this.ai.failure(), 'load'));
  readonly setup = computed(() => connectionSetup(this.ai.configs()));
  readonly modellessName = computed(() => {
    const setup = this.setup();
    return setup.state === 'modelless' ? connectionLabel(setup.connection) : '';
  });
}
