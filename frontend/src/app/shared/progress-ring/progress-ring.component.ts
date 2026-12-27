import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

/** A ring filled to the known share of a running task, sized to an icon slot. */
@Component({
  selector: 'app-progress-ring',
  template: `<svg viewBox="0 0 16 16" aria-hidden="true">
    <circle class="track" cx="8" cy="8" r="6.5" stroke-width="2" pathLength="100" />
    <circle
      class="arc"
      cx="8"
      cy="8"
      r="6.5"
      stroke-width="2"
      pathLength="100"
      stroke-dasharray="100"
      [attr.stroke-dashoffset]="100 - percent()"
    />
  </svg>`,
  styleUrl: './progress-ring.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: {
    role: 'progressbar',
    'aria-valuemin': '0',
    'aria-valuemax': '100',
    '[attr.aria-valuenow]': 'percent()',
    '[attr.aria-label]': 'ariaLabel()',
  },
})
export class ProgressRingComponent {
  readonly value = input.required<number>();
  readonly ariaLabel = input.required<string>();

  protected readonly percent = computed(() => {
    const share = Number.isNaN(this.value()) ? 0 : this.value();
    return Math.round(Math.min(Math.max(share, 0), 1) * 100);
  });
}
