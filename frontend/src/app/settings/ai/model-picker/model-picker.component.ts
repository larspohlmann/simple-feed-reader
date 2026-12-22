import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
  linkedSignal,
  output,
  untracked,
  viewChild,
} from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { RecommendationCapabilities } from '../../../core/ai-availability.service';
import { LanguageService } from '../../../core/i18n/language.service';
import { ButtonComponent } from '../../../shared/button/button.component';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { FieldComponent } from '../../../shared/field/field.component';
import {
  SearchableSelectComponent,
  SelectOption,
} from '../../../shared/searchable-select/searchable-select.component';
import { SegmentedChoiceComponent } from '../../../shared/segmented-choice/segmented-choice.component';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import {
  AiModel,
  AiSettingsService,
  MODEL_KINDS,
  ModelKind,
  SCORING_FAMILIES,
} from '../ai-settings.service';

function offeredKinds(models: readonly AiModel[]): readonly ModelKind[] {
  return MODEL_KINDS.filter((kind) => models.some((model) => model.kind === kind));
}

/** Picks one model out of the list the service holds. It saves nothing: the host does. */
@Component({
  selector: 'app-ai-model-picker',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FieldComponent,
    SearchableSelectComponent,
    SegmentedChoiceComponent,
    SpinnerComponent,
    TranslocoPipe,
  ],
  templateUrl: './model-picker.component.html',
  styleUrl: './model-picker.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ModelPickerComponent {
  readonly ai = inject(AiSettingsService);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);
  private readonly root = viewChild.required<ElementRef<HTMLElement>>('root');

  readonly provider = input.required<string>();
  readonly inputId = input.required<string>();
  readonly groupLabel = input.required<string>();
  readonly currentKind = input<ModelKind>('llm');
  readonly saveLabel = input.required<string>();
  readonly cancelLabel = input.required<string>();
  readonly failure = input<string | null>(null);

  readonly save = output<string>();
  readonly dismiss = output<void>();
  readonly retry = output<void>();

  readonly modelKinds = MODEL_KINDS;

  readonly unofferedKinds = computed(() => {
    const offered = offeredKinds(this.ai.models());
    return MODEL_KINDS.filter((kind) => !offered.includes(kind));
  });

  /** The current kind is read untracked, so a write behind the picker keeps the reader's pick. */
  readonly modelKind = linkedSignal<readonly AiModel[], ModelKind>({
    source: () => this.ai.models(),
    computation: (models) => untracked(() => this.openingKind(models)),
  });

  readonly chosenModel = linkedSignal<
    { models: readonly AiModel[]; kind: ModelKind },
    string | null
  >({
    source: () => ({ models: this.ai.models(), kind: this.modelKind() }),
    computation: () => null,
  });

  readonly modelOptions = computed<SelectOption[]>(() => {
    // translate() is one-shot: reading the language re-runs this on a switch.
    this.language.lang();
    return this.ai
      .models()
      .filter((model) => model.kind === this.modelKind())
      .map((model) => ({
        value: model.id,
        label: [model.id, this.familyTag(model)].filter(Boolean).join(' · '),
        hint: this.modelHint(model.capabilities),
      }));
  });

  readonly chosenModelHint = computed(
    () => this.modelOptions().find((option) => option.value === this.chosenModel())?.hint ?? null,
  );

  readonly offeredScoringFamilies = computed(() => {
    const models = this.ai.models();
    return SCORING_FAMILIES.filter((family) => models.some((model) => model.family === family));
  });

  noneOfferedId(kind: ModelKind): string {
    return `${this.inputId()}-none-${kind}`;
  }

  noneOfferedIds(): string | null {
    const ids = this.unofferedKinds().map((kind) => this.noneOfferedId(kind));
    return ids.length ? ids.join(' ') : null;
  }

  saveChosenModel(): void {
    const model = this.chosenModel();
    if (model) this.save.emit(model);
  }

  retryLoading(): void {
    this.retry.emit();
    this.focus();
  }

  focus(): void {
    this.root().nativeElement.focus();
  }

  private openingKind(models: readonly AiModel[]): ModelKind {
    const current = this.currentKind();
    const offered = offeredKinds(models);

    return offered.includes(current) ? current : (offered[0] ?? current);
  }

  private familyTag(model: AiModel): string | null {
    return model.family ? this.i18n.translate(`settings.ai.modelFamily.${model.family}`) : null;
  }

  private modelHint(capabilities: RecommendationCapabilities): string | undefined {
    const differences = [
      capabilities.reasons ? null : 'settings.ai.modelHint.noReasons',
      capabilities.profile === 'borrowed' ? 'settings.ai.modelHint.borrowedProfile' : null,
    ].filter((key) => key !== null);

    return differences.map((key) => this.i18n.translate(key)).join(' · ') || undefined;
  }
}
