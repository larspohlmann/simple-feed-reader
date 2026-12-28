import {
  Component,
  ElementRef,
  OnChanges,
  computed,
  effect,
  inject,
  input,
  output,
  untracked,
  viewChild,
} from '@angular/core';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { ArticleSiteComponent } from '../article-site/article-site.component';
import { EntrySourceComponent } from '../../entry/entry-source/entry-source.component';
import { EntryPillsComponent } from '../../entry/entry-pills/entry-pills.component';
import { EntryActionsComponent } from '../../entry/entry-actions/entry-actions.component';
import { EntryCommentsComponent } from '../entry-comments/entry-comments.component';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { EntryDto, SubscriptionTagDto } from '../../models';
import { ReaderModeService } from '../content/reader-mode.service';
import { ArticleSource } from '../content/article-source.service';
import { EntryShareRecorder } from '../share/entry-share-recorder';
import { SHARE_RECORDER } from '../share/share-recorder';
import { LanguageService } from '../../../core/i18n/language.service';
import { type TrailingPart } from '../reading/reading-scope.service';
import { EpisodePanelsComponent } from '../episode-panels/episode-panels.component';
import { ListenRowComponent } from '../listen-row/listen-row.component';
import { LinkCardsComponent } from '../link-cards/link-cards.component';
import { ThreadRepliesComponent } from '../thread-replies/thread-replies.component';
import { PostMediaComponent } from '../../media/post-media/post-media.component';
import { entryMediumRatio } from '../../entry-medium';
import { QuotedPostComponent } from '../../quoted-post/quoted-post.component';
import { SocialCountsComponent } from '../social-counts/social-counts.component';
import { SocialCountsRowComponent } from '../social-counts/social-counts-row.component';
import { PostActionsView } from '../../entry-social';
import { SocialCountsService } from '../social-counts/social-counts.service';
import { ArticlePostActions } from '../post-actions/article-post-actions.service';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { SubscriptionRows } from '../../state/subscription-rows';
import { isSavedArticlesFeed } from '../../state/social-sections';
import { FindFeedsButtonComponent } from '../find-feeds/find-feeds-button.component';
import { CommentsService } from '../entry-comments/comments.service';
import { CommentsForecast } from '../entry-comments/comments-forecast';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { HandedAutoplayRegion, handedAutoplayRegion } from '../../media/autoplay/autoplay-region';
import { entryRelativeTime } from '../../format';
import { EntryDiscussionLinkComponent } from '../entry-comments/entry-discussion-link.component';
import { LabelButtonDirective } from '../../labels/label-button.directive';
import { EntryCornerFlagsComponent } from '../../entry/entry-corner-flags/entry-corner-flags.component';
import { VotePillComponent } from '../../vote-pill/vote-pill.component';
import {
  ARTICLE_BACK_LABEL_KEYS,
  ArticlePageComponent,
  ArticleReturn,
} from '../article-page/article-page.component';
import { ArticlePageSlotDirective } from '../article-page/article-page-slot.directive';
import { provideArticlePage } from '../article-page/provide-article-page';
import { EntryArticlePage } from './entry-article-page';
import { SummaryLinkComponent } from '../summary/summary-link.component';
import { VoteValue } from '../../vote-pill/vote';
import { Observable } from 'rxjs';
import { RelatedArticles } from '../related-articles/related-articles';
import { RelatedArticlesComponent } from '../related-articles/related-articles.component';
import { RelatedArticlesLinkComponent } from '../related-articles/related-articles-link.component';

const LEMMY_ACTIONS: PostActionsView = {
  isReposted: false,
  canRepost: false,
  canReply: true,
  canQuote: false,
};

@Component({
  selector: 'app-reader-view',
  imports: [
    IconComponent,
    ListActionDirective,
    FlagToggleDirective,
    LabelButtonDirective,
    EntrySourceComponent,
    ArticleSiteComponent,
    EntryPillsComponent,
    VotePillComponent,
    EntryActionsComponent,
    SummaryLinkComponent,
    TranslocoPipe,
    ErrorBannerComponent,
    EntryCommentsComponent,
    EpisodePanelsComponent,
    LinkCardsComponent,
    ThreadRepliesComponent,
    ListenRowComponent,
    QuotedPostComponent,
    PostMediaComponent,
    SocialCountsComponent,
    SocialCountsRowComponent,
    EntryCornerFlagsComponent,
    EntryDiscussionLinkComponent,
    RelatedArticlesComponent,
    RelatedArticlesLinkComponent,
    FindFeedsButtonComponent,
    ArticlePageComponent,
    ArticlePageSlotDirective,
  ],
  providers: [
    ArticleSource,
    ReaderModeService,
    { provide: SHARE_RECORDER, useClass: EntryShareRecorder },
    EntryArticlePage,
    HandedAutoplayRegion,
    RelatedArticles,
    provideArticlePage({ source: EntryArticlePage, autoplayRegion: handedAutoplayRegion }),
  ],
  templateUrl: './reader-view.component.html',
  styleUrl: './reader-view.component.scss',
})
export class ReaderViewComponent implements OnChanges {
  protected readonly ratio = entryMediumRatio;

  readonly entry = input.required<EntryDto>();
  readonly tags = input<SubscriptionTagDto[]>([]);
  readonly fullscreen = input(false);
  readonly returnsTo = input<ArticleReturn>('list');
  protected readonly backLabelKeys = ARTICLE_BACK_LABEL_KEYS;
  protected readonly actions = inject(EntryActionHandler);
  protected readonly voteOnEntry = (to: VoteValue): Observable<void> =>
    this.actions.vote(this.entry(), to);

  readonly openOriginal = output<void>();
  readonly back = output<void>();

  private readonly page = viewChild(ArticlePageComponent);
  private readonly commentsSection = viewChild(EntryCommentsComponent, {
    read: ElementRef<HTMLElement>,
  });
  private readonly postMedia = viewChild(PostMediaComponent, { read: ElementRef<HTMLElement> });
  private readonly quotedPost = viewChild(QuotedPostComponent, {
    read: ElementRef<HTMLElement>,
  });
  private readonly linkCards = viewChild(LinkCardsComponent, { read: ElementRef<HTMLElement> });
  private readonly threadReplies = viewChild(ThreadRepliesComponent, {
    read: ElementRef<HTMLElement>,
  });
  private readonly relatedRow = viewChild(RelatedArticlesComponent);
  private readonly relatedSection = computed(() => this.relatedRow()?.section());
  private readonly socialCountsRow = viewChild(SocialCountsComponent);
  private readonly socialCounts = computed(() => this.socialCountsRow()?.host);
  private readonly comments = inject(CommentsService);
  private readonly commentsForecast = new CommentsForecast(
    this.entry,
    this.comments,
    inject(SocialCountsService),
  );
  protected readonly trailingParts: readonly TrailingPart[] = [
    { query: this.postMedia, joinsFocus: false },
    { query: this.quotedPost, joinsFocus: false },
    { query: this.linkCards, joinsFocus: false },
    { query: this.threadReplies, joinsFocus: false },
    { query: this.socialCounts, joinsFocus: false },
    { query: this.relatedSection, joinsFocus: false },
    {
      query: this.commentsSection,
      joinsFocus: true,
      expectedHeight: this.commentsForecast.expectedHeight,
    },
  ];
  private readonly responses = inject(ArticlePostActions);
  private readonly subscriptions = inject(SubscriptionsStore);
  protected readonly lemmyConnected = computed(() =>
    this.subscriptions
      .socialAccounts()
      .some((account) => account.network === 'lemmy' && account.status === 'connected'),
  );
  protected readonly lemmyActions = computed<PostActionsView | null>(() =>
    this.lemmyConnected() ? LEMMY_ACTIONS : null,
  );
  protected readonly readerMode = inject(ReaderModeService);
  private readonly language = inject(LanguageService);
  protected readonly source = inject(ArticleSource);
  private readonly subscriptionRows = inject(SubscriptionRows);
  protected readonly feedSearchUrl = computed(() => {
    const site = this.source.articleSite();
    if (site) return site.url;
    const row = this.subscriptionRows.find(this.entry().subscriptionId);
    return row && isSavedArticlesFeed(row) ? this.entry().url : null;
  });
  private readonly entryPage = inject(EntryArticlePage);
  protected readonly audio = this.entryPage.audio;
  private readonly autoplay = inject(ListAutoplayCoordinator);
  protected readonly related = inject(RelatedArticles);
  protected readonly partsPending = computed(
    () => this.related.answerPending() || this.subscriptions.awaitingFirstRows(),
  );

  readonly mode = this.readerMode.mode;
  private readonly openId = computed(() => this.entry().id);

  constructor() {
    inject(HandedAutoplayRegion).handOver(() => this.commentsSection()?.nativeElement);
    effect(() => {
      this.openId();
      untracked(() => this.autoplay.soundChanged(false));
    });
    effect(() => {
      const id = this.openId();
      untracked(() => this.related.show({ kind: 'entry', id }));
    });
  }

  ngOnChanges(): void {
    this.source.show(this.entry());
  }

  protected replyToPost(entry: EntryDto): void {
    this.responses.reply(entry, 'lemmy', null);
  }

  protected scrollToComments(): void {
    this.page()?.scrollToElement(this.commentsSection()?.nativeElement);
  }

  protected reloadSocialCounts(): void {
    this.socialCountsRow()?.reload();
  }

  /** The inline error's retry action — refetches the open entry's body. */
  retryBody(): void {
    this.source.retryBody();
  }

  toggleMode(): void {
    this.readerMode.toggle();
  }

  when(entry: EntryDto): string {
    return entryRelativeTime(entry, this.language.lang());
  }
}
