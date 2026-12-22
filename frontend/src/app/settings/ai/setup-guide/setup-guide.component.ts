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
import { IconComponent } from '../../../shared/icon/icon.component';
import { isPickerFailure } from '../ai-failure';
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

  readonly pickerFailure = computed(() => {
    const connection = this.connection();
    const scoped = this.ai.failure();
    if (!connection || !scoped) return null;
    if (!isPickerFailure(scoped.scope, { purpose: 'choose', configId: connection.id })) return null;

    return this.failureText.message(scoped.failure);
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
