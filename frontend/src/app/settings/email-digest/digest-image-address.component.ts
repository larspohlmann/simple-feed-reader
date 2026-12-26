import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  input,
  linkedSignal,
  signal,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { DigestService } from '../../core/preferences/digest.service';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { inputValue } from '../../shared/input-value';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { WarningBoxComponent } from '../../shared/warning-box/warning-box.component';
import { DigestImageCheck } from './digest-image-check.service';
import { parseImageAddress } from './image-address';

function isRefused(typed: string): boolean {
  return typed.trim() !== '' && parseImageAddress(typed) === null;
}

/** The address linked digest images load from, and whether it works (#3269). */
@Component({
  selector: 'app-digest-image-address',
  imports: [
    ButtonComponent,
    IconComponent,
    SettingsRowComponent,
    TranslocoPipe,
    WarningBoxComponent,
  ],
  templateUrl: './digest-image-address.component.html',
  styleUrl: './digest-image-address.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DigestImageAddressComponent {
  private readonly digest = inject(DigestService);
  private readonly check = inject(DigestImageCheck);

  readonly disabled = input.required<boolean>();

  protected readonly defaultAddress = this.digest.imageBaseUrlDefault;
  private readonly saved = computed(() => this.digest.imageBaseUrl() ?? '');
  protected readonly typed = linkedSignal(() => this.saved());
  protected readonly invalid = signal(false);
  protected readonly checkStatus = computed(() =>
    this.typed() === this.saved() ? this.check.status() : null,
  );

  protected onInput(event: Event): void {
    this.typed.set(inputValue(event));
    if (!isRefused(this.typed())) this.invalid.set(false);
  }

  protected onChange(event: Event): void {
    this.typed.set(inputValue(event));
    this.invalid.set(isRefused(this.typed()));
    if (!this.invalid()) this.save(parseImageAddress(this.typed()));
  }

  protected checkAgain(statusBox: HTMLElement): void {
    this.check.start(this.digest.imageBaseUrl());
    statusBox.focus();
  }

  private save(address: string | null): void {
    this.typed.set(address ?? '');
    if (address === this.digest.imageBaseUrl()) return;
    this.digest.setImageBaseUrl(address);
    this.check.start(address);
  }
}
