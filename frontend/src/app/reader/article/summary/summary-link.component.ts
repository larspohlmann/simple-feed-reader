import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { ArticleSummaryActions } from './article-summary-actions';

/** The link that has the article summarized; it shows only while a summary can be asked for. */
@Component({
  selector: 'app-summary-link',
  imports: [TranslocoPipe, IconComponent, ListActionDirective],
  templateUrl: './summary-link.component.html',
  styleUrl: './summary-link.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SummaryLinkComponent {
  protected readonly actions = inject(ArticleSummaryActions);
}
