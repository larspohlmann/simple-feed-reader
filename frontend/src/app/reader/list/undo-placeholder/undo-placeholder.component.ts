import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../../shared/button/button.component';
import { UndoOffer } from '../../state/undo-offers';

/** Stands where a hidden Trending story's card was, for as long as the hide can be taken back (#3192). */
@Component({
  selector: 'app-undo-placeholder',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, ButtonComponent],
  templateUrl: './undo-placeholder.component.html',
  styleUrl: './undo-placeholder.component.scss',
})
export class UndoPlaceholderComponent {
  readonly offer = input.required<UndoOffer>();
}
