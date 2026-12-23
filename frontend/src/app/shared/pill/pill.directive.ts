import { computed, Directive, input } from '@angular/core';

export type PillSize = 'mark' | 'badge' | 'compact' | 'chip' | 'control';
export type PillTone =
  | 'neutral'
  | 'outline'
  | 'filled'
  | 'accent'
  | 'signal'
  | 'plain'
  | 'success'
  | 'warning'
  | 'danger';

/** Gives its host the shared pill look of `styles/_pill.scss`; the host keeps its own ARIA. */
@Directive({
  selector: '[appPill]',
  host: {
    class: 'app-pill',
    '[class]': 'sizeAndTone()',
    '[class.is-pressed]': 'pressed()',
  },
})
export class PillDirective {
  readonly appPill = input.required<PillSize>();
  readonly tone = input<PillTone>('neutral');
  readonly pressed = input(false);

  protected readonly sizeAndTone = computed(
    () => `app-pill-${this.appPill()} app-pill-${this.tone()}`,
  );
}
