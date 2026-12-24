import { DestroyRef, Directive, ElementRef, computed, inject, input } from '@angular/core';
import { BusyDirective } from '../../shared/busy/busy.directive';
import { EntryActionHandler } from '../entry/entry-actions/entry-action-handler';
import { EntryDto } from '../models';
import { LabelMenu } from './label-menu.service';

/** The button that opens an entry's label menu: the flag toggles' look, but a menu button, never `aria-pressed`. */
@Directive({
  selector: 'button[appLabelButton]',
  hostDirectives: [{ directive: BusyDirective, inputs: ['appBusy: appLabelButtonBusy'] }],
  host: {
    class: 'flag-toggle',
    'aria-haspopup': 'menu',
    '[class.on]': 'appLabelButton().labels.length > 0',
    '[attr.aria-expanded]': 'isOpen()',
    '(click)': 'openMenu()',
  },
})
export class LabelButtonDirective {
  readonly appLabelButton = input.required<EntryDto>();
  readonly menuPlacement = input<'under' | 'beside'>('under');
  private readonly menu = inject(LabelMenu);
  private readonly button: HTMLElement = inject(ElementRef).nativeElement;
  private readonly actions = inject(EntryActionHandler);
  protected readonly isOpen = computed(() => this.menu.isOpenAt(this.button));

  constructor() {
    inject(DestroyRef).onDestroy(() => this.menu.closeAt(this.button));
  }

  protected openMenu(): void {
    if (this.menuPlacement() === 'beside') {
      this.menu.openBeside(this.appLabelButton(), this.button, this.actions);
    } else {
      this.menu.open(this.appLabelButton(), this.button, this.actions);
    }
  }
}
