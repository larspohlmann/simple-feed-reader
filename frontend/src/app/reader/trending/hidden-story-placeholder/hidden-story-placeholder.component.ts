import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../../shared/button/button.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { UndoOffer } from '../../state/undo-offers';

/** Stands where a hidden Trending story's card was, for as long as the hide can be taken back (#3192). */
@Component({
  selector: 'app-hidden-story-placeholder',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, ButtonComponent, IconComponent],
  templateUrl: './hidden-story-placeholder.component.html',
  styleUrl: './hidden-story-placeholder.component.scss',
})
export class HiddenStoryPlaceholderComponent {
  readonly offer = input.required<UndoOffer>();
}
