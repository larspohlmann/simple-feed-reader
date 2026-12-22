import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { offersTuning, RecommendationTuningField } from '../../../core/ai-availability.service';
import { FieldComponent } from '../../../shared/field/field.component';
import { InfoTipComponent } from '../../../shared/info-tip/info-tip.component';
import { inputChecked, inputValue } from '../../../shared/input-value';
import { AiConfig, AiSettingsService } from '../ai-settings.service';

@Component({
  selector: 'app-ai-model-tuning',
  imports: [FieldComponent, InfoTipComponent, TranslocoPipe],
  templateUrl: './model-tuning.component.html',
  styleUrl: './model-tuning.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ModelTuningComponent {
  readonly ai = inject(AiSettingsService);

  readonly config = input.required<AiConfig>();

  /** The server's own `Range(1..8)`. */
  readonly concurrencyOptions: readonly number[] = [1, 2, 3, 4, 5, 6, 7, 8];

  /** A string, because `placeholder` rejects a number under strict template checking. */
  readonly defaultMaxBatchSize = computed(() => String(this.ai.defaultMaxBatchSize() ?? ''));

  readonly offersAnyToggle = computed(() =>
    (['suppressReasoning', 'slowModel', 'maxBatchSize'] as const).some((field) =>
      this.offersField(field),
    ),
  );

  offersField(field: RecommendationTuningField): boolean {
    return offersTuning(this.config().capabilities, field);
  }

  toggleReasoning(event: Event): void {
    this.ai.setReasoning(this.config().id, inputChecked(event));
  }

  toggleSlowModel(event: Event): void {
    this.ai.setSlowModel(this.config().id, inputChecked(event));
  }

  /** An empty field means "no claim, the default stands", never `NaN`. */
  setMaxBatchSize(event: Event): void {
    const entered = inputValue(event);
    this.ai.setMaxBatchSize(this.config().id, entered === '' ? null : Number(entered));
  }

  setBatchConcurrency(event: Event): void {
    this.ai.setBatchConcurrency(this.config().id, Number(inputValue(event)));
  }
}
