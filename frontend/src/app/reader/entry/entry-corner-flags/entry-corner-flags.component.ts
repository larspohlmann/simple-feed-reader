import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { EntryActionHandler } from '../entry-actions/entry-action-handler';
import { LabelButtonDirective } from '../../labels/label-button.directive';
import { EntryDto } from '../../models';

/** The favourite, keep and label discs in an article's bottom corner. */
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
}
