import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../../shared/icon/icon.component';
import { NoFeedAnswer } from './no-feed-answer';

@Component({
  selector: 'app-no-feed-answer',
  imports: [IconComponent, TranslocoPipe],
  template: `
    @let key = 'dialog.addFeed.noFeed.' + answer().key;
    <app-icon [name]="answer().icon" size="3xl" />
    <h3>{{ key + '.title' | transloco }}</h3>
    <p>{{ key + '.text' | transloco }}</p>
  `,
  styleUrl: './no-feed-answer.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { role: 'alert' },
})
export class NoFeedAnswerComponent {
  readonly answer = input.required<NoFeedAnswer>();
}
