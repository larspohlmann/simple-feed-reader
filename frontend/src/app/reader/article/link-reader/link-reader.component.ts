import {
  Component,
  ElementRef,
  computed,
  effect,
  inject,
  input,
  output,
  untracked,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import {
  ARTICLE_BACK_LABEL_KEYS,
  ArticlePageComponent,
  ArticleReturn,
} from '../article-page/article-page.component';
import { noAutoplayRegion, provideArticlePage } from '../article-page/provide-article-page';
import { LinkArticleSource } from './link-article-source.service';
import { ArticleSummaryActions } from '../summary/article-summary-actions';
import { SummaryLinkComponent } from '../summary/summary-link.component';
import { ArticlePageSlotDirective } from '../article-page/article-page-slot.directive';
import { RelatedArticles } from '../related-articles/related-articles';
import { RelatedArticlesComponent } from '../related-articles/related-articles.component';
import { RelatedArticlesLinkComponent } from '../related-articles/related-articles-link.component';
import { type TrailingPart } from '../reading/reading-scope.service';

/** A link card's page in the reader, with only the chrome a page that is no entry has. */
@Component({
  selector: 'app-link-reader',
  imports: [
    TranslocoPipe,
    ArticlePageComponent,
    ArticlePageSlotDirective,
    SummaryLinkComponent,
    RelatedArticlesComponent,
    RelatedArticlesLinkComponent,
  ],
  providers: [
    RelatedArticles,
    provideArticlePage({ source: LinkArticleSource, autoplayRegion: noAutoplayRegion }),
  ],
  templateUrl: './link-reader.component.html',
  styleUrl: './link-reader.component.scss',
})
export class LinkReaderComponent {
  readonly fullscreen = input(false);
  readonly returnsTo = input.required<ArticleReturn>();

  readonly back = output<void>();

  protected readonly source = inject(LinkArticleSource);
  protected readonly summary = inject(ArticleSummaryActions);
  protected readonly backLabelKeys = ARTICLE_BACK_LABEL_KEYS;

  private readonly related = inject(RelatedArticles);
  private readonly relatedHost = viewChild(RelatedArticlesComponent, {
    read: ElementRef<HTMLElement>,
  });
  protected readonly trailingParts: readonly TrailingPart[] = [
    {
      query: computed(() => (this.related.shown() ? this.relatedHost() : undefined)),
      joinsFocus: false,
    },
  ];

  constructor() {
    effect(() => {
      const url = this.source.url();
      untracked(() => this.related.show(url === null ? null : { kind: 'link', url }));
    });
  }
}
