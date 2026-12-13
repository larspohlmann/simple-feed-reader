import {
  Component,
  Injector,
  afterNextRender,
  computed,
  effect,
  inject,
  input,
  output,
  untracked,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ArticlePageComponent } from '../article-page/article-page.component';
import { noAutoplayRegion, provideArticlePage } from '../article-page/provide-article-page';
import { LinkArticleSource } from './link-article-source.service';
import { ArticleSummaryActions } from '../summary/article-summary-actions';
import { SummaryLinkComponent } from '../summary/summary-link.component';
import { ArticlePageSlotDirective } from '../article-page/article-page-slot.directive';
import { RelatedArticles } from '../related-articles/related-articles';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { RelatedArticlesComponent } from '../related-articles/related-articles.component';
import { RelatedArticlesLinkComponent } from '../related-articles/related-articles-link.component';

/** Where the back button returns: the article the card sits in, or the list. */
export type LinkReaderReturn = 'article' | 'list';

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
  readonly returnsTo = input.required<LinkReaderReturn>();

  readonly back = output<void>();

  protected readonly source = inject(LinkArticleSource);
  protected readonly summary = inject(ArticleSummaryActions);
  protected readonly backLabelKey = computed(() =>
    this.returnsTo() === 'article' ? 'reader.backToArticle' : 'reader.backToList',
  );

  private readonly page = viewChild(ArticlePageComponent);
  private readonly relatedSection = viewChild(RelatedArticlesComponent);
  private readonly related = inject(RelatedArticles);
  private readonly trendingEnabled = inject(PreferencesService).trendingEnabled;
  private readonly injector = inject(Injector);

  constructor() {
    effect(() => {
      const url = this.trendingEnabled() ? this.source.url() : null;
      untracked(() => this.related.show(url === null ? null : { kind: 'link', url }));
    });
  }

  protected scrollToRelated(): void {
    afterNextRender(
      () => this.page()?.scrollToElement(this.relatedSection()?.element.nativeElement),
      { injector: this.injector },
    );
  }
}
