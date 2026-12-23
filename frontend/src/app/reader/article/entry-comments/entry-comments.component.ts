import { OwnInstanceHrefDirective } from '../../own-instance/own-instance-href.directive';
import { Observable } from 'rxjs';
import {
  ChangeDetectionStrategy,
  Component,
  NgZone,
  computed,
  effect,
  inject,
  input,
  output,
  signal,
  untracked,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { IconButtonDirective } from '../../../shared/icon-button/icon-button.directive';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { SkeletonComponent } from '../../../shared/skeleton/skeleton.component';
import { WarningBoxComponent } from '../../../shared/warning-box/warning-box.component';
import { AvatarComponent } from '../../../shared/avatar/avatar.component';
import { LanguageService } from '../../../core/i18n/language.service';
import { SOCIAL_NETWORK_NAMES, SocialNetworkName } from '../../../core/social-network';
import { ArticlePostActions } from '../post-actions/article-post-actions.service';
import { entryLinkNetwork } from '../../own-instance/entry-link-facts';
import { buildItemKey } from '../../state/item-key';
import { CommentsService, commentTotal } from './comments.service';
import { relativeTime } from '../../format';
import { EntryDto } from '../../models';
import { EntryCommentDto, EntryCommentPostDto, EntryCommentVoteDto } from '../../entry-comment';
import { VoteValue } from '../../vote-pill/vote';
import { PostActionsView, likeableSocial } from '../../entry-social';
import { mediumRatio } from '../../entry-medium';
import { PostMediaComponent } from '../../media/post-media/post-media.component';
import { QuotedPostComponent } from '../../quoted-post/quoted-post.component';
import { LinkCardComponent } from '../../link-card/link-card.component';
import { CommentActionsComponent } from './comment-actions.component';
import { SocialCountsRowComponent } from '../social-counts/social-counts-row.component';
import { ServerHtmlDirective } from '../../../shared/server-html/server-html.directive';
import { NeedsServerDirective } from '../../../offline/needs-server.directive';
import { SelectionRegionDirective } from '../selection-share/selection-region.directive';
import { LinkRegionDirective } from '../link-menu/link-region.directive';

type CommentsEntry = Pick<
  EntryDto,
  | 'id'
  | 'canonicalItemId'
  | 'comments'
  | 'commentCount'
  | 'discussionUrl'
  | 'discussionHomeUrl'
  | 'social'
  | 'community'
>;

const DEEPEST_INDENT = 5;

@Component({
  selector: 'app-entry-comments',
  imports: [
    SelectionRegionDirective,
    LinkRegionDirective,
    OwnInstanceHrefDirective,
    NgTemplateOutlet,
    TranslocoPipe,
    IconComponent,
    PillDirective,
    IconButtonDirective,
    ListActionDirective,
    SkeletonComponent,
    WarningBoxComponent,
    AvatarComponent,
    PostMediaComponent,
    QuotedPostComponent,
    LinkCardComponent,
    SocialCountsRowComponent,
    CommentActionsComponent,
    ServerHtmlDirective,
    NeedsServerDirective,
  ],
  templateUrl: './entry-comments.component.html',
  styleUrl: './entry-comments.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EntryCommentsComponent {
  readonly entry = input.required<CommentsEntry>();
  readonly refreshed = output<void>();

  private readonly service = inject(CommentsService);
  private readonly likeActions = new WeakMap<EntryCommentPostDto, () => Observable<void>>();
  private readonly voteActions = new WeakMap<
    EntryCommentDto,
    (to: VoteValue) => Observable<void>
  >();
  private readonly responses = inject(ArticlePostActions);
  private readonly language = inject(LanguageService);
  private readonly zone = inject(NgZone);
  private readonly now = signal(Date.now());
  private readonly key = computed(() => buildItemKey(this.entry()));
  private readonly loadsOnOpen = computed(() => this.entry().comments === 'auto');

  readonly state = computed(() => this.service.state(this.entry())());
  protected readonly total = computed(() => commentTotal(this.entry(), this.state()));
  protected readonly likeable = computed(() => likeableSocial(this.entry()) !== null);
  protected readonly linkNetwork = computed(() => entryLinkNetwork(this.entry()));
  readonly network = computed(() => {
    const social = this.entry().social;
    return social ? SOCIAL_NETWORK_NAMES[social.network] : null;
  });
  readonly retryInSeconds = computed(() => {
    const state = this.state();
    if (state.status !== 'throttled') return 0;
    return Math.max(0, Math.ceil((state.retryAt - this.now()) / 1000));
  });
  private readonly throttledUntil = computed(() => {
    const state = this.state();
    return state.status === 'throttled' ? state.retryAt : null;
  });

  constructor() {
    effect(() => {
      this.key();
      if (this.loadsOnOpen()) untracked(() => this.service.load(this.entry()));
    });
    effect((onCleanup) => {
      const until = this.throttledUntil();
      if (until !== null) onCleanup(this.countDownTo(until));
    });
  }

  load(): void {
    this.service.load(this.entry());
  }

  reload(): void {
    this.service.reload(this.entry());
  }

  refresh(): void {
    this.service.reload(this.entry());
    this.refreshed.emit();
  }

  /** One function per post, so the counts row's input holds still between change detections. */
  buildLikeAction(post: EntryCommentPostDto): () => Observable<void> {
    const built = this.likeActions.get(post);
    if (built) return built;
    const action = () => this.service.toggleLike(this.entry(), post);
    this.likeActions.set(post, action);
    return action;
  }

  toggleRepost(post: EntryCommentPostDto): void {
    this.service.toggleRepost(this.entry(), post);
  }

  reply(network: SocialNetworkName, post: EntryCommentPostDto): void {
    this.responses.reply(this.entry(), network, post.address);
  }

  /** One function per comment, so the vote pill's input holds still between change detections. */
  buildVoteAction(comment: EntryCommentDto): (to: VoteValue) => Observable<void> {
    const built = this.voteActions.get(comment);
    if (built) return built;
    const action = (to: VoteValue) => this.service.vote(this.entry(), comment, to);
    this.voteActions.set(comment, action);
    return action;
  }

  lemmyActionsOf(vote: EntryCommentVoteDto): PostActionsView {
    return { isReposted: false, canRepost: false, canReply: vote.canReply, canQuote: false };
  }

  replyOnLemmy(vote: EntryCommentVoteDto): void {
    this.responses.reply(this.entry(), 'lemmy', vote.address);
  }

  quote(network: SocialNetworkName, post: EntryCommentPostDto): void {
    this.responses.quote(this.entry(), network, post.address);
  }

  deleteReply(comment: EntryCommentDto): void {
    const network = comment.vote?.isOwn ? 'lemmy' : (likeableSocial(this.entry())?.network ?? null);
    if (network !== null) {
      this.responses.delete(this.entry(), network, comment);
    }
  }

  when(iso: string): string {
    return relativeTime(iso, this.language.lang());
  }

  indentOf(comment: EntryCommentDto): number {
    return Math.min(comment.depth, DEEPEST_INDENT);
  }

  canDelete(comment: EntryCommentDto): boolean {
    return (this.likeable() && comment.post?.isOwn === true) || comment.vote?.isOwn === true;
  }

  ratioOf(comment: EntryCommentDto): number {
    return mediumRatio(comment.media[0]);
  }

  // Outside the zone: an in-zone interval never lets whenStable() settle.
  private countDownTo(until: number): () => void {
    this.now.set(Date.now());
    const ticker = this.zone.runOutsideAngular(() =>
      setInterval(() => {
        this.now.set(Date.now());
        if (Date.now() >= until) clearInterval(ticker);
      }, 1000),
    );
    return () => clearInterval(ticker);
  }
}
