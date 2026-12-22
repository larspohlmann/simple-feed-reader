import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

/** A determinate bar without layout shift, 2px high unless its user sets `--progress-hairline-height`. */
@Component({
  selector: 'app-progress-hairline',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (active()) {
      <div
        class="bar"
        role="progressbar"
        aria-valuemin="0"
        aria-valuemax="100"
        [attr.aria-valuenow]="percent()"
        [attr.aria-label]="label()"
      >
        <span [style.width.%]="percent()"></span>
      </div>
    }
  `,
  styleUrl: './progress-hairline.component.scss',
})
export class ProgressHairlineComponent {
  readonly active = input.required<boolean>();
  /** 0..1 */
  readonly value = input.required<number>();
  readonly label = input<string | null>(null);

  readonly percent = computed(() => Math.round(Math.min(1, Math.max(0, this.value())) * 100));
}
