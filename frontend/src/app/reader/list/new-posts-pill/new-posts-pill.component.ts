import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { NewPosts } from '../../state/new-posts';

@Component({
  selector: 'app-new-posts-pill',
  imports: [IconComponent, TranslocoPipe],
  templateUrl: './new-posts-pill.component.html',
  styleUrl: './new-posts-pill.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class NewPostsPillComponent {
  readonly newPosts = input.required<NewPosts>();
  readonly show = output<void>();
  readonly dismiss = output<void>();
}
