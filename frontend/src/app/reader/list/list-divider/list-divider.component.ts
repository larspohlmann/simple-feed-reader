import { ChangeDetectionStrategy, Component, input } from '@angular/core';

/** A quiet, non-sticky rule across the list with a label at its start: a for-you run's boundary, either end of a
 *  followed story's new entries, or the end of the posts put above an open list. */
@Component({
  selector: 'app-list-divider',
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './list-divider.component.html',
  styleUrl: './list-divider.component.scss',
})
export class ListDividerComponent {
  readonly label = input.required<string>();
}
