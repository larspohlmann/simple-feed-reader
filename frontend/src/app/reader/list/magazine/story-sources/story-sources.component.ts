import { OwnInstanceHrefDirective } from '../../../own-instance/own-instance-href.directive';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  input,
  linkedSignal,
  signal,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { TranslocoPipe } from '@jsverse/transloco';
import { EntryDto, EntryListRowDto } from '../../../models';
import { EntryActionHandler } from '../../../entry/entry-actions/entry-action-handler';
import { LanguageService } from '../../../../core/i18n/language.service';
import { entryRelativeTime } from '../../../format';
import { withoutLinkLines } from '../../../entry/entry-text';
import { FaviconComponent } from '../../../../shared/favicon/favicon.component';
import { IconComponent } from '../../../../shared/icon/icon.component';
import { PillDirective } from '../../../../shared/pill/pill.directive';
import { leadOf, otherArticlesOf } from '../../../state/list-item';
import { sameMembers } from '../../../state/same-members';
import { SubscriptionRows } from '../../../state/subscription-rows';
import { feedAvatarUrl } from '../../../state/social-sections';
import { entryNetwork, sourceNameOf } from '../../../entry/entry-source/source-name';
import { RenditionsDirective } from '../../renditions.directive';
import { MINI_CARD_THUMB_SIZES } from '../../rendition-sizes';
import { StorySharersComponent } from '../../../trending/story-sharers/story-sharers.component';
import { ArticleFace, articleFaceOf, entryFaceOf } from '../../../trending/shared-article-card';
import { OpenInReaderComponent } from '../../../link-card/open-in-reader.component';
import { STORY_ICON } from '../../../trending/story';
import { StoryArticleDto, TrendingStoryDto } from '../../../trending/trending.models';
import { SocialTextComponent } from '../../../social-text/social-text.component';
import { NetworkLogoComponent } from '../../../../shared/network-logo/network-logo.component';
import { SocialNetworkName } from '../../../../core/social-network';
import { pluralKey } from '../../../../core/i18n/plural-key';
import { DEFAULT_TRENDING_WINDOW } from '../../../trending/trending-window';
import { injectShownTrendingWindow } from '../../../trending/shown-trending-window';

const SHOWN_POSTS = 3;

interface MiniCard extends ArticleFace {
  entry: EntryDto;
  shares: EntryListRowDto[];
  network: SocialNetworkName | null;
  feed: string;
  avatarUrl: string | null;
  when: string;
  clampedTitle: boolean;
}

let nextId = 0;

/** A post's link card names its link, so a title need not repeat the URL. */
function postTitle(post: EntryDto, text: string): string {
  const card = post.linkCards[0];
  return card ? withoutLinkLines(text).trim() || card.title : text;
}

const sameEntries = (left: readonly EntryDto[], right: readonly EntryDto[]): boolean =>
  sameMembers(new Set(left), new Set(right));

@Component({
  selector: 'app-story-sources',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    OwnInstanceHrefDirective,
    NgTemplateOutlet,
    TranslocoPipe,
    FaviconComponent,
    IconComponent,
    PillDirective,
    RenditionsDirective,
    StorySharersComponent,
    OpenInReaderComponent,
    SocialTextComponent,
    NetworkLogoComponent,
  ],
  templateUrl: './story-sources.component.html',
  styleUrl: './story-sources.component.scss',
})
export class StorySourcesComponent {
  readonly story = input.required<TrendingStoryDto>();

  protected readonly leadOf = leadOf;
  private readonly actions = inject(EntryActionHandler);
  private readonly language = inject(LanguageService);
  private readonly rows = inject(SubscriptionRows);

  private readonly copies = computed(() => otherArticlesOf(this.story()), { equal: sameEntries });
  private readonly listed = computed(() => [...this.copies(), ...this.story().posts], {
    equal: sameEntries,
  });
  private readonly shownWindow = injectShownTrendingWindow();
  protected readonly count = computed(() => this.listed().length);
  protected readonly countKey = computed(() =>
    pluralKey(`reader.storyMore.${this.shownWindow() ?? DEFAULT_TRENDING_WINDOW}`, this.count()),
  );
  protected readonly thumbSizes = MINI_CARD_THUMB_SIZES;
  protected readonly storyIcon = STORY_ICON;
  private readonly brokenThumbs = linkedSignal<readonly EntryDto[], ReadonlySet<number>>({
    source: this.listed,
    computation: () => new Set(),
  });
  protected readonly articleCards = computed(() =>
    this.copies().map((copy) => this.articleCard(copy)),
  );
  private readonly postCards = computed(() =>
    this.story().posts.map((post) => this.postCard(post)),
  );
  private readonly allPostsShown = signal(false);
  protected readonly shownPostCards = computed(() =>
    this.allPostsShown() ? this.postCards() : this.postCards().slice(0, SHOWN_POSTS),
  );
  protected readonly hiddenPostCount = computed(
    () => this.postCards().length - this.shownPostCards().length,
  );
  protected readonly expanded = signal(false);
  protected readonly panelId = `more-sources-${nextId++}`;

  toggle(event: Event): void {
    event.stopPropagation();
    this.expanded.update((open) => !open);
  }

  showAllPosts(event: Event): void {
    event.stopPropagation();
    this.allPostsShown.set(true);
  }

  private articleCard(copy: StoryArticleDto): MiniCard {
    const face = articleFaceOf(copy);
    return this.miniCard(copy, face, {
      shares: copy.shares,
      clampedTitle: false,
      network: null,
      feed: face.site ?? sourceNameOf(copy, this.rows),
      avatarUrl: feedAvatarUrl(this.rows.find(copy.subscriptionId)),
    });
  }

  private postCard(post: EntryDto): MiniCard {
    const face = entryFaceOf(post);
    return this.miniCard(
      post,
      { ...face, title: postTitle(post, face.title) },
      {
        shares: [],
        clampedTitle: true,
        network: entryNetwork(post, this.rows),
        feed: sourceNameOf(post, this.rows),
        avatarUrl: post.poster?.imageUrl ?? feedAvatarUrl(this.rows.find(post.subscriptionId)),
      },
    );
  }

  private miniCard(
    entry: EntryDto,
    face: ArticleFace,
    byline: Pick<MiniCard, 'shares' | 'clampedTitle' | 'network' | 'feed' | 'avatarUrl'>,
  ): MiniCard {
    return {
      ...face,
      ...byline,
      entry,
      picture: this.brokenThumbs().has(entry.id) ? null : face.picture,
      when: entryRelativeTime(entry, this.language.lang()),
    };
  }

  protected markBroken(entryId: number): void {
    this.brokenThumbs.update((broken) => new Set(broken).add(entryId));
  }

  open(entry: EntryDto): void {
    this.actions.open(entry);
  }
}
