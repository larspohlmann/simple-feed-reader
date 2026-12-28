import {
  Component,
  ElementRef,
  computed,
  contentChildren,
  effect,
  inject,
  input,
  output,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { TranslocoPipe } from '@jsverse/transloco';
import { injectCovered } from '../../../shared/scroll-host/page-layer';
import { ScrollProgressRail } from '../../../shared/progress-rail/scroll-progress-rail';
import { ProxiedImageDirective } from '../../../shared/proxied-image/proxied-image.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { FaviconComponent } from '../../../shared/favicon/favicon.component';
import { LoadingOverlayComponent } from '../../../shared/loading-overlay/loading-overlay.component';
import { WarningBoxComponent } from '../../../shared/warning-box/warning-box.component';
import { ReadingWidthService } from '../../../core/preferences/reading-width.service';
import { ArticleLayerComponent } from '../article-layer/article-layer.component';
import { ArticleBody } from '../article-content/article-body.service';
import { ArticleContentComponent } from '../article-content/article-content.component';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { PaywallNoticeComponent } from '../paywall-notice/paywall-notice.component';
import { ReaderTocComponent } from '../reader-toc/reader-toc.component';
import { ShareAvailability } from '../share/share-availability';
import { ShareButtonComponent } from '../share/share-button.component';
import { SelectionShareComponent } from '../selection-share/selection-share.component';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { ArticleScrollRestore } from '../reading/article-scroll-restore.service';
import { ReadingScope, type TrailingPart } from '../reading/reading-scope.service';
import { TocEntry, collectToc } from '../reading/reading-toc';
import { estimateReadingMinutes } from '../decorators/reading-time';
import { ARTICLE_PAGE_SOURCE, type ArticlePageBody } from './article-page-source';
import { ArticlePageSlotDirective, ArticlePageSlotName } from './article-page-slot.directive';
import { ArticleSettle } from './article-settle';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { isHttpUrl } from '../../../shared/url-host';
import { OwnInstanceHrefDirective } from '../../own-instance/own-instance-href.directive';
import { LightboxPictureDirective } from '../../../shared/lightbox/lightbox-picture.directive';
import { NeedsServerDirective } from '../../../offline/needs-server.directive';
import { ConnectivityService, injectOffline } from '../../../offline/connectivity.service';
import { ArticleSummaryComponent } from '../summary/article-summary.component';
import { SelectionRegionDirective } from '../selection-share/selection-region.directive';
import { ArticleLinkMenu } from '../link-menu/article-link-menu.service';
import { LinkBubbleComponent } from '../link-menu/link-bubble.component';
import { LinkRegionDirective } from '../link-menu/link-region.directive';

function sameBody(left: ArticlePageBody | null, right: ArticlePageBody | null): boolean {
  if (left === null || right === null) return left === right;
  return (
    left.html === right.html && left.pageUrl === right.pageUrl && left.network === right.network
  );
}

interface PlaceholderBlock {
  readonly kind: 'paragraph' | 'heading';
  readonly lines: readonly number[];
  readonly lastLineWidth: string;
}

function placeholderBlock(
  kind: PlaceholderBlock['kind'],
  lineCount: number,
  lastLineWidth: string,
): PlaceholderBlock {
  return { kind, lines: Array.from({ length: lineCount }, (_, index) => index), lastLineWidth };
}

const PLACEHOLDER_SHAPE: readonly PlaceholderBlock[] = [
  placeholderBlock('paragraph', 4, '70%'),
  placeholderBlock('paragraph', 5, '45%'),
  placeholderBlock('heading', 1, '55%'),
  placeholderBlock('paragraph', 4, '80%'),
];

/** Where an article page's back button returns: the article it was opened from, or the list. */
export type ArticleReturn = 'article' | 'list';

export const ARTICLE_BACK_LABEL_KEYS: Readonly<Record<ArticleReturn, string>> = {
  article: 'reader.backToArticle',
  list: 'reader.backToList',
};

/** One article page — its layer, skeleton and reading aids — filled by a view through its source and slots. */
@Component({
  selector: 'app-article-page',
  imports: [
    SelectionRegionDirective,
    LinkRegionDirective,
    LinkBubbleComponent,
    NeedsServerDirective,
    OwnInstanceHrefDirective,
    LightboxPictureDirective,
    NgTemplateOutlet,
    TranslocoPipe,
    ProxiedImageDirective,
    IconComponent,
    ListActionDirective,
    FaviconComponent,
    LoadingOverlayComponent,
    WarningBoxComponent,
    PaywallNoticeComponent,
    ReaderTocComponent,
    ArticleLayerComponent,
    ArticleContentComponent,
    ShareButtonComponent,
    SelectionShareComponent,
    ArticleSummaryComponent,
  ],
  providers: [ReadingScope, ArticleSelection, ArticleLinkMenu, ArticleScrollRestore],
  templateUrl: './article-page.component.html',
  styleUrl: './article-page.component.scss',
})
export class ArticlePageComponent {
  protected readonly connectivity = inject(ConnectivityService);
  protected readonly offline = injectOffline();
  readonly fullscreen = input(false);
  readonly backLabel = input.required<string>();
  readonly trailing = input<readonly TrailingPart[]>([]);
  /** Lays the loading overlay over the page without taking its body away. */
  readonly busy = input(false);
  /** Holds the placeholders while the view's own parts below the byline still load. */
  readonly partsPending = input(false);
  readonly shareInCornerWhenNarrow = input(false);

  readonly openOriginal = output<void>();
  readonly back = output<void>();

  protected readonly source = inject(ARTICLE_PAGE_SOURCE);
  protected readonly scope = inject(ReadingScope);
  protected readonly sharing = inject(ShareAvailability);
  protected readonly readingWidth = inject(ReadingWidthService).width;
  protected readonly shareUrl = computed(() =>
    this.sharing.available() ? this.source.url() : null,
  );
  private readonly linkMenu = inject(ArticleLinkMenu);
  protected readonly working = computed(() => this.busy() || this.linkMenu.opening());
  private readonly restore = inject(ArticleScrollRestore);
  private readonly lightbox = inject(ArticleLightbox);
  private readonly autoplay = inject(ListAutoplayCoordinator);
  private readonly covered = injectCovered();

  private readonly slots = contentChildren(ArticlePageSlotDirective);
  protected readonly notices = this.slotNamed('notices');
  protected readonly afterBody = this.slotNamed('afterBody');
  protected readonly footer = this.slotNamed('footer');

  private readonly articleContent = viewChild(ArticleContentComponent);
  private readonly articleBody = viewChild(ArticleContentComponent, { read: ArticleBody });
  private readonly content = computed(() => this.articleContent()?.element);
  private readonly leadImage = viewChild<ElementRef<HTMLImageElement>>('leadImage');
  private readonly titleHeading = viewChild<ElementRef<HTMLElement>>('titleHeading');
  private readonly region = viewChild<ElementRef<HTMLElement>>('region');
  private readonly layer = viewChild(ArticleLayerComponent);
  private readonly scroller = computed(() => this.layer()?.scroller());

  protected readonly progressRail = new ScrollProgressRail({
    scroller: this.scroller,
    contentBottom: this.scope.readingEnd,
    layout: this.scope.readingEnd,
  });

  // `tocOpen` lives here, not in the TOC, so it survives the reader/original swap.
  protected readonly toc = signal<TocEntry[]>([]);
  protected readonly tocOpen = signal(false);

  protected readonly leadEnlargeable = computed(() => isHttpUrl(this.source.lead()?.url ?? ''));
  protected readonly body = computed(() => this.source.body(), { equal: sameBody });
  protected readonly readingMinutes = computed(() =>
    estimateReadingMinutes(this.body()?.html ?? ''),
  );

  protected readonly settle = new ArticleSettle({
    key: this.source.key,
    loading: this.source.loading,
    expectsBody: computed(() => this.body() !== null),
    region: computed(() => this.region()?.nativeElement),
    partsPending: this.partsPending,
  });
  protected readonly hiddenUntilSettled = computed(() => (this.settle.settled() ? null : ''));
  protected readonly placeholderShape = PLACEHOLDER_SHAPE;

  constructor() {
    this.restore.connect(this.layer);
    effect(() => {
      this.source.key();
      untracked(() => {
        this.toc.set([]);
        this.tocOpen.set(false);
        this.lightbox.forgetArticle();
      });
    });
    effect(() =>
      this.lightbox.showLead(this.leadImage()?.nativeElement ?? null, this.source.leadVersions()),
    );
    effect(() => {
      const covered = this.covered();
      untracked(() => (covered ? this.goQuiet() : this.autoplay.resume()));
    });
    this.scope.connect({ scroller: this.scroller, content: this.content, trailing: this.trailing });
    this.scope.observeResizes();
    inject(ArticleSelection).connect();
  }

  protected enlargeLead(event: Event): void {
    if (this.lightbox.openArticleAt(event.target as HTMLImageElement)) event.preventDefault();
  }

  protected scrollToTop(): void {
    this.restore.abort(); // don't let a restore fight the jump
    this.layer()?.scrollToTop(this.titleHeading()?.nativeElement);
  }

  protected scrollToHeading(id: string): void {
    this.scrollToElement(
      this.content()?.nativeElement.querySelector<HTMLElement>(`#${CSS.escape(id)}`),
    );
  }

  /** Scroll the reading pane to an element, clearing the chrome that covers the scroller. */
  scrollToElement(target: HTMLElement | null | undefined): void {
    const scroller = this.scroller();
    if (!scroller || !target) return;
    this.restore.abort(); // a jump takes over from any in-flight restore
    const top = scroller.toContentY(target.getBoundingClientRect().top);
    this.layer()?.jumpTo(Math.max(0, top - scroller.scrollPaddingTop()));
  }

  protected onDecorated(host: HTMLElement): void {
    this.toc.set(collectToc(host));
    this.scope.refresh();
    // Runs on the original render and again when the reader content swaps in.
    this.restore.reseat();
    this.settle.markDecorated();
  }

  protected onScroll(scrollTop: number): void {
    if (!this.layer()?.leaving()) this.restore.remember(scrollTop);
  }

  /** Beneath another article this one stays mounted, so nothing in it stops by being destroyed. */
  private goQuiet(): void {
    this.autoplay.suspend();
    this.autoplay.stopAll();
    this.articleBody()?.quiet();
    this.lightbox.forgetArticle();
  }

  private slotNamed(name: ArticlePageSlotName) {
    return computed(() => this.slots().find((slot) => slot.name() === name)?.template ?? null);
  }
}
