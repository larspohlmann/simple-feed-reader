import { Directive, input } from '@angular/core';

/** A control whose state has not loaded: disabled and announced busy, its look from `theme/_busy.scss` (#2779).
 *  `appBusyPending` only announces a change still waiting on its answer. */
@Directive({
  selector: 'button[appBusy]',
  host: {
    '[class.busy]': 'appBusy()',
    '[disabled]': 'appBusy()',
    '[attr.aria-busy]': 'appBusy() || appBusyPending() || null',
  },
})
export class BusyDirective {
  readonly appBusy = input(false);
  readonly appBusyPending = input(false);
}
