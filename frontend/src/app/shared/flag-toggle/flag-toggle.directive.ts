import { Directive, input } from '@angular/core';

/** An entry-state toggle (favourite, keep, read); the look lives in `styles/_flag-toggle.scss`. */
@Directive({
  selector: 'button[appFlagToggle]',
  host: {
    class: 'flag-toggle',
    '[class.on]': 'appFlagToggle()',
    '[attr.aria-pressed]': 'appFlagToggle()',
    '[class.busy]': 'appFlagToggleBusy()',
    '[disabled]': 'appFlagToggleBusy()',
    '[attr.aria-busy]': 'appFlagToggleBusy() || appFlagTogglePending() || null',
  },
})
export class FlagToggleDirective {
  readonly appFlagToggle = input.required<boolean>();
  /** True while the state this toggle shows has not loaded: dimmed, disabled, no pulse. */
  readonly appFlagToggleBusy = input(false);
  /** True while a change waits on its answer: announced as busy, but neither dimmed nor disabled. */
  readonly appFlagTogglePending = input(false);
}
