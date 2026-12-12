import { ChangeDetectionStrategy, Component, effect, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { AiAvailabilityService } from '../../core/ai-availability.service';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { toastOnSaved } from '../../shared/toast/saved-toast';
import { AiConfig } from '../ai/ai-settings.service';
import { reloadOnConnectionChange } from '../connection-choice';
import { ConnectionSelectComponent } from '../connection-select/connection-select.component';
import { SummariesSettingsService } from './summaries-settings.service';

/** What the LLM does for article summaries: whether it writes them, and which connection does. */
@Component({
  selector: 'app-summaries-section',
  imports: [
    ConnectionSelectComponent,
    ErrorBannerComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  providers: [SummariesSettingsService],
  templateUrl: './summaries-section.component.html',
  styleUrl: './summaries-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SummariesSectionComponent {
  readonly connections = input<readonly AiConfig[]>([]);
  readonly svc = inject(SummariesSettingsService);
  private readonly availability = inject(AiAvailabilityService);

  constructor() {
    this.svc.load();
    reloadOnConnectionChange(this.connections, () => this.svc.load());
    toastOnSaved(this.svc, 'settings.summaries.saved');
    effect(() => {
      const state = this.svc.state();
      if (!state) return;
      this.availability.applySummaries({
        available: state.enabled && state.connection !== null,
        model: state.connection?.model ?? null,
      });
    });
  }

  onEnabled(enabled: boolean): void {
    this.svc.saveInstant({ enabled });
  }

  onConnection(connectionId: number | null): void {
    this.svc.saveInstant({ connectionId });
  }
}
