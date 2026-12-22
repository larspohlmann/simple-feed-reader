import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { EntryActionHandler } from '../entry-actions/entry-action-handler';
import { LabelButtonDirective } from '../../labels/label-button.directive';
import { isLabellable } from '../../labels/labellable';
import { EntryDto } from '../../models';

/** The favourite and keep discs in an article's bottom-left corner, and the label disc while the entry takes labels. */
@Component({
  selector: 'app-entry-corner-flags',
  imports: [TranslocoPipe, FlagToggleDirective, LabelButtonDirective, IconComponent],
  templateUrl: './entry-corner-flags.component.html',
  styleUrl: './entry-corner-flags.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EntryCornerFlagsComponent {
  readonly entry = input.required<EntryDto>();
  protected readonly actions = inject(EntryActionHandler);
  protected readonly labelsShown = computed(() => isLabellable(this.entry()));
}
