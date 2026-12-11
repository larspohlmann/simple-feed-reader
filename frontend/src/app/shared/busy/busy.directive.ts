import { Directive, inject, input } from '@angular/core';
import { ConnectivityService } from '../../offline/connectivity.service';

/** A control whose state has not loaded: disabled and announced busy, its look from `theme/_busy.scss` (#2779).
 *  `appBusyPending` only announces a change still waiting on its answer. Offline, it is disabled too (#2830). */
@Directive({
  selector: 'button[appBusy]',
  host: {
    '[class.busy]': 'appBusy()',
    '[disabled]': 'appBusy() || connectivity.offline()',
    '[attr.aria-busy]': 'appBusy() || appBusyPending() || null',
  },
})
export class BusyDirective {
  protected readonly connectivity = inject(ConnectivityService);
  readonly appBusy = input(false);
  readonly appBusyPending = input(false);
}
