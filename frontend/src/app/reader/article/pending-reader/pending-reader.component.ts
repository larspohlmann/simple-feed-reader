import { Component, input, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import {
  ARTICLE_BACK_LABEL_KEYS,
  ArticlePageComponent,
  ArticleReturn,
} from '../article-page/article-page.component';
import { noAutoplayRegion, provideArticlePage } from '../article-page/provide-article-page';
import { PendingPageSource } from './pending-page-source.service';

/** The article page's skeleton, held where a page on its way will open. */
@Component({
  selector: 'app-pending-reader',
  imports: [TranslocoPipe, ArticlePageComponent],
  providers: [
    PendingPageSource,
    provideArticlePage({ source: PendingPageSource, autoplayRegion: noAutoplayRegion }),
  ],
  templateUrl: './pending-reader.component.html',
})
export class PendingReaderComponent {
  readonly fullscreen = input(false);
  readonly returnsTo = input.required<ArticleReturn>();

  readonly back = output<void>();

  protected readonly backLabelKeys = ARTICLE_BACK_LABEL_KEYS;
}
