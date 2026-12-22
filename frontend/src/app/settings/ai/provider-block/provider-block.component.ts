import {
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
import { AiFailureText } from '../ai-failure-text';
import { AiProvider } from '../ai-providers';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { handOverFocus } from '../focus-hand-over';
import { ModelPickerComponent } from '../model-picker/model-picker.component';
import { ModelRowComponent } from '../model-row/model-row.component';

@Component({
  selector: 'app-ai-provider-block',
  imports: [IconComponent, ModelPickerComponent, ModelRowComponent, TranslocoPipe],
  templateUrl: './provider-block.component.html',
  styleUrl: './provider-block.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProviderBlockComponent {
  readonly ai = inject(AiSettingsService);
  private readonly failureText = inject(AiFailureText);
  private readonly picker = viewChild(ModelPickerComponent);
  private readonly heading = viewChild.required<ElementRef<HTMLElement>>('heading');
  private readonly addLink = viewChild<ElementRef<HTMLElement>>('addLink');

  readonly provider = input.required<AiProvider>();

  readonly finish = output<number>();
  readonly added = output<AiConfig>();

  /** The model whose address and key a further one copies. */
  readonly source = computed(() => this.provider().models[0]);
  readonly headingId = computed(() => `ai-provider-${this.source().id}`);
  readonly keyId = computed(() => `ai-provider-key-${this.source().id}`);
  readonly offersAnotherModel = computed(() =>
    this.provider().models.every((config) => config.model !== null),
  );

  readonly addFailure = computed(() =>
    this.failureText.forPicker(this.ai.failure(), {
      purpose: 'add',
      configId: this.source().id,
    }),
  );

  constructor() {
    handOverFocus(
      this.picker,
      computed(() => (this.addLink() ?? this.heading()).nativeElement),
    );
  }

  addModel(sourceId: number, model: string): void {
    this.ai.addModel(sourceId, model, (config) => this.added.emit(config));
  }
}
