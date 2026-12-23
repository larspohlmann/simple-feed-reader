import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ButtonComponent } from '../../../shared/button/button.component';
import { ConfirmData } from '../../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../../shared/confirm-dialog/confirm.service';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { FieldComponent } from '../../../shared/field/field.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { inputValue } from '../../../shared/input-value';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import { AiFailureText } from '../ai-failure-text';
import { AiProvider } from '../ai-providers';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { handOverFocus, takeLostFocus } from '../focus-hand-over';
import { ModelPickerComponent } from '../model-picker/model-picker.component';
import { ModelTuningComponent } from '../model-tuning/model-tuning.component';
import { moveRadioFocus } from './move-radio-focus';
import { PillDirective } from '../../../shared/pill/pill.directive';

@Component({
  selector: 'app-ai-model-row',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FieldComponent,
    IconComponent,
    ModelPickerComponent,
    ModelTuningComponent,
    SpinnerComponent,
    PillDirective,
    TranslocoPipe,
  ],
  templateUrl: './model-row.component.html',
  styleUrl: './model-row.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ModelRowComponent {
  readonly ai = inject(AiSettingsService);
  private readonly confirm = inject(ConfirmService);
  private readonly i18n = inject(TranslocoService);
  private readonly failureText = inject(AiFailureText);
  private readonly radio = viewChild<ElementRef<HTMLElement>>('radio');
  private readonly chevron = viewChild<ElementRef<HTMLElement>>('chevron');
  private readonly renameInput = viewChild<ElementRef<HTMLElement>>('renameInput');
  private readonly picker = viewChild(ModelPickerComponent);

  readonly config = input.required<AiConfig>();
  readonly provider = input.required<AiProvider>();

  readonly finish = output<number>();

  readonly value = inputValue;
  readonly moveRadioFocus = moveRadioFocus;
  private readonly expanded = signal(false);
  readonly renaming = signal(false);
  readonly renameText = signal('');

  readonly checking = computed(() => this.ai.switchingTo() === this.config().id);
  readonly showsPicker = computed(
    () => this.config().model !== null && this.ai.isPicking('choose', this.config().id),
  );
  readonly open = computed(() => this.expanded() || this.showsPicker());
  readonly settingsId = computed(() => `ai-model-settings-${this.config().id}`);

  readonly failure = computed(() =>
    this.failureText.forPicker(this.ai.failure(), {
      purpose: 'choose',
      configId: this.config().id,
    }),
  );

  readonly refusal = computed(() =>
    this.failureText.forActivation(this.ai.failure(), this.config().id),
  );

  private readonly isOnlyModel = computed(() => this.provider().models.length === 1);
  private readonly takesKeyAlong = computed(
    () => this.isOnlyModel() && this.provider().apiKeyHint !== null,
  );

  constructor() {
    const chevron = computed(() => this.chevron()?.nativeElement);
    handOverFocus(this.picker, chevron);
    handOverFocus(
      computed(() => this.renameInput()?.nativeElement),
      chevron,
    );
    // The added banner's switch button is disabled during the check, and the browser then drops its focus.
    takeLostFocus(
      computed(() => (this.refusal() === null ? undefined : this.radio()?.nativeElement)),
    );
  }

  /** The browser moves the dot on a click; undone here, it follows `active`, which the server decides. */
  switchTo(event: Event): void {
    event.preventDefault();
    if (this.config().active || this.ai.busy()) return;

    this.ai.activate(this.config().id);
  }

  toggle(): void {
    if (!this.open()) {
      this.expanded.set(true);
      return;
    }

    if (this.showsPicker()) this.ai.stopPicking();
    this.renaming.set(false);
    this.expanded.set(false);
  }

  changeModel(): void {
    this.expanded.set(true);
    this.ai.loadModels(this.config().id);
  }

  startRename(): void {
    this.renameText.set(this.config().name ?? '');
    this.renaming.set(true);
  }

  saveName(event: Event): void {
    event.preventDefault();
    if (this.ai.busy()) return;

    this.ai.rename(this.config().id, this.renameText().trim() || null);
    this.renaming.set(false);
  }

  confirmDelete(model: string): void {
    this.confirmRemoval({
      title: this.i18n.translate('settings.ai.row.deleteTitle', { model }),
      message: this.buildMessage([
        'deleteMessage',
        this.config().active ? 'deleteInUse' : null,
        this.takesKeyAlong() ? 'deleteLast' : null,
        'deletePicked',
      ]),
      confirmLabel: this.i18n.translate('settings.ai.row.delete'),
    });
  }

  removeUnfinished(): void {
    this.confirmRemoval({
      title: this.i18n.translate('settings.ai.row.removeTitle', {
        provider: this.provider().label,
      }),
      message: this.buildMessage(['removeMessage', this.takesKeyAlong() ? 'removeKey' : null]),
      confirmLabel: this.i18n.translate('settings.ai.row.remove'),
    });
  }

  /** The provider's last row takes its unseen configurations along, or the provider would come back. */
  private confirmRemoval(question: ConfirmData): void {
    const unseen = this.isOnlyModel() ? this.provider().spares : [];
    const removed = [...unseen, this.config()];

    this.confirm.confirmThen({ ...question, danger: true }, () =>
      removed.forEach((config) => this.ai.remove(config.id)),
    );
  }

  private buildMessage(sentences: readonly (string | null)[]): string {
    return sentences
      .filter((sentence) => sentence !== null)
      .map((sentence) =>
        this.i18n.translate(`settings.ai.row.${sentence}`, { provider: this.provider().label }),
      )
      .join(' ');
  }
}
