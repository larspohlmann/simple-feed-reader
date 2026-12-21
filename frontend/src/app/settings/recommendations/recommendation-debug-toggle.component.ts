import {
  ChangeDetectionStrategy,
  Component,
  effect,
  inject,
  linkedSignal,
  untracked,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { InfoTipComponent } from '../../shared/info-tip/info-tip.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';
import { toastOnSaved } from '../../shared/toast/saved-toast';
import { RecommendationSettingsService } from './recommendation-settings.service';

/** The switch that makes every run keep its call log; saves the moment it is flipped. */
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
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecommendationDebugToggleComponent {
  readonly svc = inject(RecommendationSettingsService);
  readonly debugEnabled = linkedSignal<boolean>(() => this.svc.state()?.debugEnabled ?? false);

  constructor() {
    this.svc.load();
    toastOnSaved(this.svc, 'settings.ai.recommendations.saved');
    effect(() => {
      if (this.svc.failure()) {
        this.debugEnabled.set(untracked(this.svc.state)?.debugEnabled ?? false);
      }
    });
  }

  onDebug(value: boolean): void {
    this.debugEnabled.set(value);
    this.svc.saveInstant({ debugEnabled: value });
  }
}
