import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  output,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../../shared/button/button.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { AiSettingsService } from '../ai-settings.service';
import { ConnectionSetup, connectionSetup } from '../connection-setup';
import { providerLabel } from '../provider-presets';

const ICONS: Readonly<Record<ConnectionSetup['state'], string>> = {
  missing: 'remove',
  modelless: 'priority_high',
  inactive: 'priority_high',
  ready: 'check',
};

@Component({
  selector: 'app-ai-status',
  imports: [ButtonComponent, IconComponent, TranslocoPipe],
  templateUrl: './ai-status.component.html',
  styleUrl: './ai-status.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AiStatusComponent {
  readonly ai = inject(AiSettingsService);
  private readonly row = viewChild.required<ElementRef<HTMLElement>>('row');

  readonly connect = output<void>();
  readonly finish = output<number>();

  readonly setup = computed(() => connectionSetup(this.ai.configs()));
  readonly icon = computed(() => ICONS[this.setup().state]);
  readonly modelInUse = computed(() => this.ai.configs().find((config) => config.active));
  readonly offersSwitch = computed(
    () => this.ai.configs().filter((config) => config.ready).length > 1,
  );

  protected readonly providerLabel = providerLabel;

  focus(): void {
    this.row().nativeElement.focus();
  }
}
