import {
  afterRenderEffect,
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
  output,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { pluralKey } from '../../../core/i18n/plural-key';
import { IconComponent } from '../../../shared/icon/icon.component';
import { AiFailureText } from '../ai-failure-text';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { ModelPickerComponent } from '../model-picker/model-picker.component';
import { ProviderFormComponent } from '../provider-form/provider-form.component';
import { providerLabel } from '../provider-presets';

@Component({
  selector: 'app-ai-setup-guide',
  imports: [IconComponent, ModelPickerComponent, ProviderFormComponent, TranslocoPipe],
  templateUrl: './setup-guide.component.html',
  styleUrl: './setup-guide.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SetupGuideComponent {
  readonly ai = inject(AiSettingsService);
  private readonly failureText = inject(AiFailureText);
  private readonly providerStep = viewChild.required<ElementRef<HTMLElement>>('providerStep');
  private readonly modelStep = viewChild.required<ElementRef<HTMLElement>>('modelStep');

  readonly connection = input.required<AiConfig | null>();

  readonly connected = output<number>();
  readonly finished = output<AiConfig>();
  readonly dismiss = output<void>();

  readonly onModelStep = computed(() => this.connection() !== null);
  readonly provider = computed(() => providerLabel(this.connection()?.baseUrl ?? ''));
  readonly modelInUse = computed(() => this.ai.activeConfig()?.model ?? null);

  protected readonly pluralKey = pluralKey;

  readonly pickerFailure = computed(() => {
    const connection = this.connection();
    if (!connection) return null;

    return this.failureText.forPicker(this.ai.failure(), {
      purpose: 'choose',
      configId: connection.id,
    });
  });

  constructor() {
    afterRenderEffect(() => {
      const openStep = this.onModelStep() ? this.modelStep() : this.providerStep();
      openStep.nativeElement.focus();
    });
  }

  saveModel(id: number, model: string): void {
    this.ai.chooseModel(id, model, (config) => this.finished.emit(config));
  }
}
