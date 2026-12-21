import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  linkedSignal,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { InfoTipComponent } from '../../shared/info-tip/info-tip.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { toastOnSaved } from '../../shared/toast/saved-toast';
import { RecommendationSettingsService } from './recommendation-settings.service';

@Component({
  selector: 'app-recommendation-debug-toggle',
  imports: [
    ErrorBannerComponent,
    InfoTipComponent,
    SettingsRowComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  providers: [RecommendationSettingsService],
  templateUrl: './recommendation-debug-toggle.component.html',
  styleUrl: './recommendation-debug-toggle.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecommendationDebugToggleComponent {
  readonly svc = inject(RecommendationSettingsService);
  private readonly savedDebugEnabled = computed(() => this.svc.state()?.debugEnabled ?? false);
  readonly debugEnabled = linkedSignal(this.savedDebugEnabled);

  constructor() {
    this.svc.load();
    toastOnSaved(this.svc, 'settings.ai.recommendations.saved');
    effect(() => {
      if (this.svc.failure()) {
        this.debugEnabled.set(this.savedDebugEnabled());
      }
    });
  }

  onDebug(value: boolean): void {
    this.debugEnabled.set(value);
    this.svc.saveInstant({ debugEnabled: value });
  }
}
