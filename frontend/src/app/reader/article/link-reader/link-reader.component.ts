import {
  Component,
  DestroyRef,
  OnChanges,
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
import { injectCovered } from '../../../shared/scroll-host/page-layer';
import { LinkCardDto } from '../../link-card/link-card';
import { relativeTime } from '../../format';
import { SignedUrl, sameSignedUrl } from '../../query/link-param';
import { OpenLinkTitle } from '../../shell/open-link-title';
import { ArticleSummaryActions } from '../summary/article-summary-actions';
import { SummaryLinkComponent } from '../summary/summary-link.component';
import { ArticlePageSlotDirective } from '../article-page/article-page-slot.directive';
import { RelatedArticles } from '../related-articles/related-articles';
import { RelatedArticlesComponent } from '../related-articles/related-articles.component';
import { RelatedArticlesLinkComponent } from '../related-articles/related-articles-link.component';
import { PageArticleSwap } from '../../shell/page-article-swap.service';
import { FindFeedsButtonComponent } from '../find-feeds/find-feeds-button.component';
import { LanguageService } from '../../../core/i18n/language.service';
import { IconComponent } from '../../../shared/icon/icon.component';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { injectOffline } from '../../../offline/connectivity.service';
import { type TrailingPart } from '../reading/reading-scope.service';

const KEEP = { mark: 'kept', icon: 'bookmark', labelKey: 'reader.keep' } as const;
const FAVORITE = { mark: 'favorite', icon: 'star', labelKey: 'reader.favorite' } as const;

/** A link card's page in the reader, with only the chrome a page that is no entry has. */
@Component({
  selector: 'app-link-reader',
  imports: [
    TranslocoPipe,
    ArticlePageComponent,
    ArticlePageSlotDirective,
    IconComponent,
    FlagToggleDirective,
    ListActionDirective,
    SummaryLinkComponent,
    RelatedArticlesComponent,
    RelatedArticlesLinkComponent,
    FindFeedsButtonComponent,
  ],
  providers: [
    LinkArticleSource,
    RelatedArticles,
    provideArticlePage({ source: LinkArticleSource, autoplayRegion: noAutoplayRegion }),
  ],
  templateUrl: './link-reader.component.html',
  styleUrl: './link-reader.component.scss',
})
export class LinkReaderComponent implements OnChanges {
  readonly target = input.required<SignedUrl>();
  readonly card = input.required<LinkCardDto | null>();
  readonly fullscreen = input(false);
  readonly returnsTo = input.required<ArticleReturn>();

  readonly back = output<void>();

  protected readonly source = inject(LinkArticleSource);
  /** Ordered as the article view that takes this page's place once it is saved. */
  protected readonly barMarks = [KEEP, FAVORITE];
  protected readonly cornerMarks = [FAVORITE, KEEP];
  protected readonly swap = inject(PageArticleSwap);
  protected readonly savingMark = computed(() => {
    const save = this.swap.saving();
    return save?.url === this.target().url ? save.mark : null;
  });
  private readonly language = inject(LanguageService);
  protected readonly published = computed(() => {
    const publishedAt = this.source.publishedAt();
    return publishedAt === null ? null : relativeTime(publishedAt, this.language.lang());
  });
  private readonly offline = injectOffline();
  private readonly shownLink = computed(() => this.target(), { equal: sameSignedUrl });
  protected readonly canSave = computed(
    () => this.source.body() !== null && this.swap.saving() === null,
  );
  protected readonly summary = inject(ArticleSummaryActions);
  protected readonly backLabelKeys = ARTICLE_BACK_LABEL_KEYS;

  private readonly covered = injectCovered();
  protected readonly related = inject(RelatedArticles);
  private readonly openLinkTitle = inject(OpenLinkTitle);
  private readonly relatedRow = viewChild(RelatedArticlesComponent);
  private readonly relatedSection = computed(() => this.relatedRow()?.section());
  protected readonly trailingParts: readonly TrailingPart[] = [
    { query: this.relatedSection, joinsFocus: false },
  ];

  constructor() {
    effect(() => {
      const url = this.source.url();
      untracked(() => this.related.show(url === null ? null : { kind: 'link', url }));
    });
    effect(() => {
      const title = this.covered() ? null : this.source.title();
      untracked(() => this.nameTab(title));
    });
    effect((onCleanup) => {
      const target = this.shownLink();
      if (untracked(this.offline)) return;
      const asking = untracked(() => this.swap.showArticleOf(target));
      onCleanup(() => asking.unsubscribe());
    });
    inject(DestroyRef).onDestroy(() => this.openLinkTitle.clear(this));
  }

  ngOnChanges(): void {
    this.source.show(this.target(), this.card());
  }

  private nameTab(title: string | null): void {
    if (title === null) this.openLinkTitle.clear(this);
    else this.openLinkTitle.show(title, this);
  }
}
