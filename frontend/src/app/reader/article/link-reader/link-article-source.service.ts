import { Injectable, computed, inject, signal, untracked } from '@angular/core';
import { Observable } from 'rxjs';
import { HeroImageDto, ImageRenditionDto, ReaderContent } from '../../models';
import { hostLabelOf } from '../../../shared/url-host';
import { UNKNOWN_RATIO } from '../../entry-medium';
import { LinkCardDto } from '../../link-card/link-card';
import { SignedUrl, sameSignedUrl } from '../../query/link-param';
import { ReaderContentService } from '../content/reader-content.service';
import { ReaderLoad } from '../content/reader-load';
import { linkPageKey } from '../reading/article-page-key';
import {
  ArticlePageBody,
  ArticlePageBodyAudio,
  ArticlePageFailure,
  ArticlePageFavicon,
  ArticlePagePaywall,
  ArticlePageSource,
} from '../article-page/article-page-source';
import { SavedSummary, SummaryTarget } from '../summary/summary.models';
import { plainTextOf } from '../summary/body-text';

/** The page behind the link its reader shows. */
@Injectable()
export class LinkArticleSource implements ArticlePageSource {
  private readonly reader = inject(ReaderContentService);
  private readonly load = new ReaderLoad();
  private readonly leadFailed = signal(false);

  private readonly shownTarget = signal<SignedUrl | null>(null);
  private readonly target = computed(() => this.shownTarget() ?? notShownYet());
  private readonly card = signal<LinkCardDto | null>(null);
  private readonly article = this.load.article;
  readonly loading = this.load.loading;

  readonly key = computed(() => linkPageKey(this.target().url));
  readonly title = computed(() => this.card()?.title || this.article()?.title || '');
  readonly shareTitle = this.title;
  readonly titleHidden = signal(false).asReadonly();
  readonly favicon = signal<ArticlePageFavicon | null>(null).asReadonly();
  readonly publishedAt = computed(() => this.article()?.publishedAt ?? null);
  readonly url = computed(
    () => this.card()?.url ?? this.article()?.url ?? this.load.failure()?.url ?? null,
  );
  readonly openUrl = this.url;
  readonly nameplate = computed(
    () =>
      this.card()?.siteName ||
      this.article()?.siteName ||
      hostLabelOf(this.url() ?? this.target().url),
  );
  readonly body = computed<ArticlePageBody | null>(() => {
    const article = this.article();
    return article === null
      ? null
      : { html: article.contentHtml, pageUrl: article.url, network: null };
  });
  readonly bodyAudio = signal<ArticlePageBodyAudio | null>(null).asReadonly();
  readonly lead = computed<HeroImageDto | null>(() => {
    const image = this.card()?.imageUrl ?? null;
    if (!this.load.failed() || this.leadFailed() || image === null) return null;
    return { url: image, width: null, height: null };
  });
  readonly expectedLeadRatio = signal<number | null>(UNKNOWN_RATIO).asReadonly();
  readonly leadVersions = signal<readonly ImageRenditionDto[]>([]).asReadonly();
  readonly paywall = computed<ArticlePagePaywall | null>(() => {
    const article = this.article();
    return article?.paywalled ? { url: article.url } : null;
  });
  readonly canRefresh = computed(() => this.article() !== null || this.load.failed());
  readonly failure = computed<ArticlePageFailure | null>(() =>
    this.load.failed()
      ? {
          messageKey: 'reader.linkFailed',
          quiet: false,
          detail: this.load.errorDetail(),
          lostConnection: this.load.lostConnection(),
        }
      : null,
  );
  readonly socialPost = signal(false).asReadonly();
  readonly summaryTarget = computed<SummaryTarget | null>(() => {
    const { url, token } = this.target();
    return { kind: 'link', url, token };
  });
  readonly savedSummary = computed<SavedSummary | null>(
    () => this.reader.findKeptSummary(this.target().url) ?? this.load.payload()?.aiSummary ?? null,
  );
  readonly summaryText = computed(() => plainTextOf(this.body()?.html ?? ''));

  /** Show a link; only another link loads, so a new card for the same one keeps the page. */
  show(target: SignedUrl, card: LinkCardDto | null): void {
    this.card.set(card);
    if (sameSignedUrl(untracked(this.shownTarget), target)) return;
    this.shownTarget.set(target);
    this.run(this.reader.load(target));
  }

  dropLead(): void {
    this.leadFailed.set(true);
  }

  reload(): void {
    this.run(this.reader.reload(this.target()));
  }

  private run(source: Observable<ReaderContent>): void {
    this.leadFailed.set(false);
    this.load.run(source);
  }
}

function notShownYet(): never {
  throw new Error('LinkArticleSource: no link shown yet');
}
