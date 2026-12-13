import { ChangeDetectionStrategy, Component, inject, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { RelatedArticles } from './related-articles';

/** The meta line's link down to the related-articles section, which it opens. */
@Component({
  selector: 'app-related-articles-link',
  imports: [TranslocoPipe],
  templateUrl: './related-articles-link.component.html',
  styleUrl: './related-articles-link.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RelatedArticlesLinkComponent {
  readonly jump = output<void>();

  protected readonly related = inject(RelatedArticles);

  protected open(event: Event): void {
    event.preventDefault();
    this.related.expand();
    this.jump.emit();
  }
}
