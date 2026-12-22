import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  linkedSignal,
  output,
  signal,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../../shared/button/button.component';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { FieldComponent } from '../../../shared/field/field.component';
import { inputValue } from '../../../shared/input-value';
import { PasswordInputComponent } from '../../../shared/password-input/password-input.component';
import { AiFailureText } from '../ai-failure-text';
import { AiSettingsService } from '../ai-settings.service';
import { PROVIDER_PRESETS } from '../provider-presets';

@Component({
  selector: 'app-ai-provider-form',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FieldComponent,
    PasswordInputComponent,
    TranslocoPipe,
  ],
  templateUrl: './provider-form.component.html',
  styleUrl: './provider-form.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProviderFormComponent {
  readonly ai = inject(AiSettingsService);
  private readonly failureText = inject(AiFailureText);

  readonly connected = output<number>();
  readonly dismiss = output<void>();

  readonly value = inputValue;
  readonly hostedPresets = PROVIDER_PRESETS.filter((preset) => preset.location === 'hosted');
  readonly localPresets = PROVIDER_PRESETS.filter((preset) => preset.location === 'local');

  readonly providerId = signal('');
  readonly preset = computed(
    () => PROVIDER_PRESETS.find((preset) => preset.id === this.providerId()) ?? null,
  );
  readonly hosted = computed(() => this.preset()?.location === 'hosted');

  readonly address = linkedSignal(() => this.preset()?.baseUrl ?? '');
  readonly apiKey = signal('');

  readonly canConnect = computed(() => {
    if (this.ai.busy() || !this.address().trim()) return false;

    return !this.hosted() || this.apiKey().trim().length > 0;
  });

  readonly failure = computed(() => this.failureText.forAction(this.ai.failure(), 'add'));

  chooseProvider(id: string): void {
    this.forgetFailure();
    this.providerId.set(id);
  }

  connect(event: Event): void {
    event.preventDefault();
    if (!this.canConnect()) return;

    this.ai.add(
      { name: null, baseUrl: this.address().trim(), apiKey: this.apiKey().trim() },
      (id) => this.finishConnecting(id),
    );
  }

  cancel(): void {
    this.forgetFailure();
    this.dismiss.emit();
  }

  private forgetFailure(): void {
    if (this.failure()) this.ai.failure.set(null);
  }

  private finishConnecting(id: number): void {
    this.apiKey.set('');
    this.connected.emit(id);
  }
}
