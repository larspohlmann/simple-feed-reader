import { Directive, input } from '@angular/core';
import { injectOffline } from './connectivity.service';

/** A button that does nothing without the server: disabled offline, and whenever `disabledOnline` says so. */
@Directive({
  selector: 'button[appNeedsServer]',
  host: { '[disabled]': 'disabledOnline() || offline()' },
})
export class NeedsServerDirective {
  protected readonly offline = injectOffline();
  readonly disabledOnline = input(false);
}
