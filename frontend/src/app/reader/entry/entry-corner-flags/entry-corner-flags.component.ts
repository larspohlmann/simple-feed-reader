import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  inject,
  input,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { BusyDirective } from '../../../shared/busy/busy.directive';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { EntryActionHandler } from '../entry-actions/entry-action-handler';
import { LabelMenu } from '../../labels/label-menu.service';
import { isLabellable } from '../../labels/labellable';
import { EntryDto } from '../../models';

/** The keep and favourite discs in an article's bottom-left corner, and the label disc while the entry takes labels. */
@Component({
  selector: 'app-entry-corner-flags',
  imports: [TranslocoPipe, FlagToggleDirective, BusyDirective, IconComponent],
  templateUrl: './entry-corner-flags.component.html',
  styleUrl: './entry-corner-flags.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EntryCornerFlagsComponent {
  readonly entry = input.required<EntryDto>();
  protected readonly actions = inject(EntryActionHandler);
  protected readonly labelPicker = inject(LabelMenu);
  protected readonly labelsShown = computed(() => isLabellable(this.entry()));

  constructor() {
    const host: HTMLElement = inject(ElementRef).nativeElement;
    inject(DestroyRef).onDestroy(() => this.labelPicker.closeWithin(host));
  }
}
