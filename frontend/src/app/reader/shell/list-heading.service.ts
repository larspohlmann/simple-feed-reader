import { Injectable, computed, inject } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { ForYouCountStore } from '../state/for-you-count.store';
import { YourStreamCountStore } from '../state/your-stream-count.store';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { StoryUnreadStore } from '../state/story-unread.store';
import { OpenStory } from '../state/open-story';
import { RecommendationsService } from '../state/recommendations.service';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { VisibilitySwitchesStore } from '../state/visibility-switches.store';
import { sumEntries } from '../state/subscription-derivations';
import { ReadingLayoutService } from '../reading-layout.service';
import {
  BySelectionKind,
  SelectionOf,
  bySelectionKind,
  searchTermOf,
  selectedSavedSearchIdOf,
  visibleSearchTerm,
  withUnreadPreference,
} from '../query/query';
import { TitleCount } from '../list/list-header/list-header.component';
import { bySwitch, items } from '../list/list-header/title-count';
import { isUnrenamedTimeline } from '../feeds/display-title';
import { SubscriptionDto } from '../models';
import { FeedGroupName } from '../../core/feed-group';
import { SocialNetworkName } from '../../core/social-network';
import { TrendingBuiltAt } from '../trending/trending-built-at';
import { TrendingWindowService } from '../trending/trending-window.service';
import { ListContext } from '../state/list-context';
import {
  countNetworkPosts,
  networkFeedKindLabels,
  SocialSection,
  feedAvatarUrl,
  isSavedArticlesFeed,
} from '../state/social-sections';
import { LabelsStore } from '../labels/labels.store';
import { awaitsLabelTallies, findLabelFolder, isCollectionSelection } from '../labels/label-folder';

/** The title, counts and refresh times heading one host's list (#2329). */
@Injectable()
export class ListHeading {
  private readonly list = inject(ListContext);
  private readonly selection = this.list.selection;
  private readonly entries = this.list.entries;
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly forYouCount = inject(ForYouCountStore);
  private readonly yourStreamCount = inject(YourStreamCountStore);
  private readonly openStory = inject(OpenStory);
  private readonly storyUnread = inject(StoryUnreadStore);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly recommendations = inject(RecommendationsService);
  private readonly savedSearches = inject(SavedSearchesStore);
  private readonly layout = inject(ReadingLayoutService);
  private readonly language = inject(LanguageService);
  private readonly i18n = inject(TranslocoService);
  private readonly visibilitySwitches = inject(VisibilitySwitchesStore);
  private readonly trendingWindow = inject(TrendingWindowService);
  private readonly trendingBuiltAt = inject(TrendingBuiltAt);
  private readonly labels = inject(LabelsStore);

  private readonly allItemsEntries = computed(() =>
    sumEntries(this.subscriptions.subscriptions(), this.visibilitySwitches.switches()),
  );

  readonly activeSavedSearchId = computed(() => selectedSavedSearchIdOf(this.selection()));

  readonly activeSavedSearch = computed(() => {
    const id = this.activeSavedSearchId();
    if (id === null) return null;
    return this.savedSearches.savedSearches().find((saved) => saved.id === id) ?? null;
  });

  private readonly selectedTagNode = computed(() => {
    const selection = this.selection();
    if (selection.kind !== 'tag') return null;
    return this.subscriptions.tagNodeById().get(selection.id) ?? null;
  });

  readonly selectedTag = computed(() => this.selectedTagNode()?.tag ?? null);

  private readonly labelFolder = computed(() => {
    const selection = this.selection();
    this.language.lang();
    return isCollectionSelection(selection)
      ? findLabelFolder(selection, this.labels, this.i18n)
      : null;
  });

  /** The glyph of the open label folder, the one its sidebar row shows. */
  readonly titleLabel = computed(() => this.labelFolder()?.glyph ?? null);

  readonly selectedSubscription = computed(() => {
    const selection = this.selection();
    if (selection.kind !== 'subscription') return null;
    return (
      this.subscriptions.subscriptions().find((subscription) => subscription.id === selection.id) ??
      null
    );
  });

  readonly titleAvatarUrl = computed(() => feedAvatarUrl(this.selectedSubscription()));

  /** Magazine only: in the dense list layout the intro would be a slab above the rows. */
  readonly feedIntroSubscription = computed(() => {
    if (this.layout.mode() !== 'magazine') return null;
    const subscription = this.selectedSubscription();
    if (subscription === null) return null;
    const hasIntro =
      this.feedIntroDescription() !== null ||
      subscription.imageUrl !== null ||
      subscription.siteUrl !== null;
    return hasIntro ? subscription : null;
  });

  readonly feedIntroDescription = computed(() => {
    const subscription = this.selectedSubscription();
    if (subscription === null) return null;
    if (subscription.description !== null) return subscription.description;
    if (!isSavedArticlesFeed(subscription)) return null;
    this.language.lang();
    return this.i18n.translate('reader.savedArticlesIntro');
  });

  readonly feedLanguage = computed(() => this.selectedSubscription()?.language ?? null);

  readonly feedIntroTitle = computed(() => this.feedIntroSubscription()?.title ?? null);

  readonly hasMore = computed(() => this.entries.nextCursor() !== null);

  /** A search request in flight, not merely any list loading. */
  readonly searching = computed(() => this.selection().kind === 'search' && this.entries.loading());

  private readonly feedFetchedAt = () => this.selectedSubscription()?.lastFetchedAt ?? null;

  private readonly lastRefreshedByKind: BySelectionKind<string | null> = {
    'for-you': () => this.recommendations.generatedAt(),
    trending: () => this.trendingBuiltAt.at(this.trendingWindow.window()),
    notifications: () => null,
    favorites: this.feedFetchedAt,
    kept: this.feedFetchedAt,
    labeled: this.feedFetchedAt,
    shared: this.feedFetchedAt,
    liked: this.feedFetchedAt,
    viewed: this.feedFetchedAt,
    'your-stream': this.feedFetchedAt,
    'saved-searches': this.feedFetchedAt,
    'saved-search': this.feedFetchedAt,
    'trending-story': this.feedFetchedAt,
    all: this.feedFetchedAt,
    tag: this.feedFetchedAt,
    network: this.feedFetchedAt,
    group: this.feedFetchedAt,
    search: this.feedFetchedAt,
    subscription: this.feedFetchedAt,
  };

  readonly lastRefreshed = computed(() =>
    bySelectionKind(this.lastRefreshedByKind, this.selection()),
  );

  readonly nextRefresh = computed(() => this.selectedSubscription()?.nextFetchAt ?? null);

  readonly newestRunId = computed(() =>
    this.selection().kind === 'for-you' ? this.recommendations.newestRunId() : null,
  );

  /** Keyed by every kind: a new selection kind must fail to compile here. */
  private readonly titleByKind: BySelectionKind<string> = {
    favorites: () => this.labelFolder()?.name ?? this.i18n.translate('reader.favorites'),
    kept: () => this.labelFolder()?.name ?? this.i18n.translate('reader.kept'),
    labeled: () => this.labelFolder()?.name ?? this.i18n.translate('reader.labeled'),
    shared: () => this.i18n.translate('reader.shared'),
    liked: () => this.i18n.translate('reader.liked'),
    viewed: () => this.i18n.translate('reader.viewed'),
    'for-you': () => this.i18n.translate('reader.forYou'),
    trending: (selection) =>
      `${this.i18n.translate('reader.trending')} · ${this.i18n.translate(`reader.trendingWindow.${selection.window}`)}`,
    notifications: () => this.i18n.translate('reader.notifications.title'),
    'your-stream': () => this.i18n.translate('reader.yourStream'),
    'saved-searches': () => this.i18n.translate('reader.savedSearches'),
    'saved-search': () =>
      this.activeSavedSearch()?.term ?? this.i18n.translate('reader.savedSearches'),
    'trending-story': (selection) =>
      this.openStory.cardOf(selection.id)?.title ??
      this.followedStories.byId(selection.id)?.headline ??
      this.i18n.translate('reader.storyFallback'),
    all: () => this.i18n.translate('reader.allItems'),
    tag: () => this.selectedTag()?.name ?? this.i18n.translate('reader.tagFallback'),
    network: (selection) => this.networkTitle(selection),
    group: (selection) => this.i18n.translate(GROUP_TITLE_KEY[selection.group]),
    search: () => `${this.searchTitlePrefix()} ${this.searchTitleBody()}`,
    subscription: () => {
      const subscription = this.selectedSubscription();
      return subscription
        ? this.feedTitle(subscription)
        : this.i18n.translate('reader.feedFallback');
    },
  };

  private networkTitle(selection: SelectionOf<'network'>): string {
    const network = this.networkName(selection.network);
    return selection.feedKind
      ? `${network} · ${this.i18n.translate(networkFeedKindLabels(selection.feedKind, selection.network).labelKey)}`
      : network;
  }

  private networkName(network: SocialNetworkName): string {
    return this.i18n.translate(`settings.social.${network}`);
  }

  private feedTitle(subscription: SubscriptionDto): string {
    const handle = this.sharedNetworkHandle(subscription);
    return handle !== null && isUnrenamedTimeline(subscription)
      ? `${subscription.title} · ${handle}`
      : subscription.title;
  }

  private sharedNetworkHandle(subscription: SubscriptionDto): string | null {
    const social = subscription.social;
    const section = social ? this.sectionOf(social.network) : null;
    if (!social || !section?.showsHandles) return null;
    return section.accounts.find((group) => group.accountId === social.accountId)?.handle ?? null;
  }

  private sectionOf(network: SocialNetworkName): SocialSection | null {
    return (
      this.subscriptions.socialSections().find((section) => section.network === network) ?? null
    );
  }

  private readonly countByKind: BySelectionKind<TitleCount> = {
    all: (selection) =>
      bySwitch(selection, this.subscriptions.totalUnread(), this.allItemsEntries()),
    tag: (selection) => {
      const node = this.selectedTagNode();
      return bySwitch(selection, node?.unreadCount ?? 0, node?.entryCount ?? 0);
    },
    network: (selection) => {
      const counts = countNetworkPosts(this.sectionOf(selection.network), selection.feedKind);
      return bySwitch(selection, counts.unreadCount, counts.entryCount);
    },
    group: (selection) => {
      const counts = this.subscriptions.feedGroupCounts()[selection.group];
      return bySwitch(selection, counts.unreadCount, counts.entryCount);
    },
    subscription: (selection) => {
      const subscription = this.selectedSubscription();
      return bySwitch(selection, subscription?.unreadCount ?? 0, subscription?.entryCount ?? 0);
    },
    favorites: () => this.labelFolder()?.count ?? items(this.subscriptions.favoritesCount()),
    kept: () => this.labelFolder()?.count ?? items(this.subscriptions.keptCount()),
    labeled: (selection) =>
      findLabelFolder(selection, this.labels, this.i18n)?.count ??
      bySwitch(selection, this.labels.unreadLabeledCount(), this.labels.labeledCount()),
    shared: () => items(this.subscriptions.sharedCount()),
    liked: () => items(this.subscriptions.likedCount()),
    viewed: () => items(this.subscriptions.viewedCount()),
    'for-you': (selection) =>
      bySwitch(selection, this.forYouCount.unread(), this.recommendations.forYouTotal()),
    'your-stream': (selection) => {
      const tally = this.yourStreamCount.tally();
      return bySwitch(selection, tally.unreadCount, tally.entryCount);
    },
    trending: () => items(this.entries.items().length),
    notifications: () => items(0),
    'saved-searches': (selection) =>
      bySwitch(selection, this.savedSearchesUnread(), this.savedSearchesTotal()),
    'saved-search': (selection) => {
      const saved = this.activeSavedSearch();
      return bySwitch(selection, saved?.unreadCount ?? 0, saved?.memberCount ?? 0);
    },
    'trending-story': (selection) => {
      const memberCount = this.openStory.memberCountOf(selection.id) ?? 0;
      return bySwitch(selection, this.storyUnread.countUnread(selection.id), memberCount);
    },
    search: () => items(0),
  };

  readonly title = computed(() => {
    // translate() is one-shot: reading the language re-runs this on a switch.
    this.language.lang();
    return bySelectionKind(this.titleByKind, this.selection());
  });

  /** The tab carries no network logo, so it names the network the header shows as one. */
  readonly tabTitle = computed(() => {
    const selection = this.selection();
    if (selection.kind !== 'notifications') return this.title();
    return `${this.networkName(selection.network)} · ${this.title()}`;
  });

  readonly titleCount = computed<TitleCount>(() =>
    bySelectionKind(this.countByKind, this.selection()),
  );

  /** How many posts the list holds, read ones included; 0 until the counts have loaded. */
  readonly entryTotal = computed(() => {
    const selection = this.selection();
    if (awaitsLabelTallies(selection, this.labels)) return 0;
    return bySelectionKind(this.countByKind, withUnreadPreference(selection, false)).value;
  });

  readonly searchTitlePrefix = computed(() => {
    this.language.lang();
    return this.i18n.translate('reader.searchResultsPrefix');
  });

  readonly searchTitleBody = computed(() => {
    this.language.lang();
    const term = this.searchTerm();
    // In flight, the previous term's rows are still on screen, so no count yet.
    if (this.searching()) return this.i18n.translate('reader.searchResults', { term });
    const count = this.entries.items().length;
    const key = this.hasMore() ? 'reader.searchResultsCountMore' : 'reader.searchResultsCount';
    return this.i18n.translate(key, { term, count });
  });

  readonly searchTitleTerm = computed(() => {
    this.language.lang();
    return this.i18n.translate('reader.searchResults', { term: this.searchTerm() });
  });

  /** The loaded count, not a total: a trailing '+' while another page is out there. */
  readonly searchCountLabel = computed<string | null>(() => {
    if (this.searching()) return null;
    const count = this.entries.items().length;
    return this.hasMore() ? `${count}+` : `${count}`;
  });

  private readonly searchTerm = computed(() => visibleSearchTerm(searchTermOf(this.selection())));

  /** A post matching two searches counts twice, so the heading matches the sidebar row. */
  private readonly savedSearchesUnread = computed(() =>
    this.savedSearches.savedSearches().reduce((sum, saved) => sum + saved.unreadCount, 0),
  );

  private readonly savedSearchesTotal = computed(() =>
    this.savedSearches.savedSearches().reduce((sum, saved) => sum + saved.memberCount, 0),
  );
}

const GROUP_TITLE_KEY: Record<FeedGroupName, string> = {
  tags: 'reader.tags',
  feeds: 'reader.feeds',
};
