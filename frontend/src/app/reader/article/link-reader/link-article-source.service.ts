import { Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import { Observable } from 'rxjs';
import { HeroImageDto, ImageRenditionDto, ReaderContent } from '../../models';
import { SignedUrl } from '../../query/link-param';
import { ReaderRouteState } from '../../shell/reader-route-state.service';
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

/** The page behind the link card the route opens; idle while none is open. */
@Injectable()
export class LinkArticleSource implements ArticlePageSource {
  private readonly reader = inject(ReaderContentService);
  private readonly routeState = inject(ReaderRouteState);
  private readonly load = new ReaderLoad();
  private readonly leadFailed = signal(false);

  private readonly card = this.routeState.openLinkCard;
  private readonly article = this.load.article;
  readonly loading = this.load.loading;

  readonly key = computed(() => linkPageKey(this.requireTarget().url));
  readonly title = computed(() => this.card()?.title || this.article()?.title || '');
  readonly shareTitle = this.title;
  readonly titleHidden = signal(false).asReadonly();
  readonly nameplate = computed(() => this.card()?.siteName ?? this.article()?.siteName ?? '');
  readonly favicon = signal<ArticlePageFavicon | null>(null).asReadonly();
  readonly url = computed(
    () => this.card()?.url ?? this.article()?.url ?? this.load.failure()?.url ?? null,
  );
  readonly openUrl = this.url;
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
    const target = this.routeState.linkTarget();
    return target === null ? null : { kind: 'link', url: target.url, token: target.token };
  });
  readonly savedSummary = computed<SavedSummary | null>(() => {
    const target = this.routeState.linkTarget();
    const kept = target === null ? null : this.reader.findKeptSummary(target.url);
    return kept ?? this.load.payload()?.aiSummary ?? null;
  });
  readonly summaryText = computed(() => plainTextOf(this.body()?.html ?? ''));

  constructor() {
    effect(() => {
      const target = this.routeState.linkTarget();
      untracked(() => (target === null ? this.load.idle() : this.run(this.reader.load(target))));
    });
  }

  dropLead(): void {
    this.leadFailed.set(true);
  }

  keepSummary(target: SummaryTarget, summary: SavedSummary): void {
    if (target.kind === 'link') {
      void this.reader.keepSummary({ url: target.url, token: target.token }, summary);
    }
  }

  reload(): void {
    const target = this.routeState.linkTarget();
    if (target !== null) this.run(this.reader.reload(target));
  }

  /** Only the open link reader reads its page, and it is mounted only while a link is open. */
  private requireTarget(): SignedUrl {
    const target = this.routeState.linkTarget();
    if (target === null) throw new Error('LinkArticleSource: no link open');
    return target;
  }

  private run(source: Observable<ReaderContent>): void {
    this.leadFailed.set(false);
    this.load.run(source);
  }
}
