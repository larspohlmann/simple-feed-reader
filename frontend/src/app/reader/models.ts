import { VoteValue } from './vote-pill/vote';
import { EntryMediumDto } from './entry-medium';
import { LinkCardDto } from './link-card/link-card';
import { ThreadPostDto } from './thread-post';
import { QuotedPostDto } from './quoted-post/quoted-post';
import { SocialAccountRefDto, SocialFeedRefDto } from './social-feed';
import { FeedGroupName } from '../core/feed-group';
import { NetworkFeedKind, SocialNetworkName } from '../core/social-network';
import { EntrySocialDto } from './entry-social';
import { ChapterDto, TranscriptDto } from './episode-detail';
import { TrendingWindow } from './trending/trending.models';
import { FeedLanguage, FeedLanguageChoice } from './feed-language';
import { SidebarTotalsDto } from './sidebar-totals';
import { LabelFilter, LabelPill } from './labels/labels.models';

export type {
  DiscoverResult,
  FeedCandidate,
  FeedPreview,
  FeedPreviewItem,
  NoPreviewReason,
  ScrapeFailureReason,
} from './feed-discovery';
export type { ChapterDto, TranscriptDto, TranscriptParagraphDto } from './episode-detail';
export type { HeroImageDto, ReaderArticle, ReaderContent, ReaderFailure } from './reader-content';
export { ENTRY_STATE_KEYS } from './entry-state.models';
export type {
  EntryListRowDto,
  EntryStateDto,
  EntryStateKey,
  SavedEntryStateDto,
} from './entry-state.models';
export type {
  SidebarTotalsDto,
  SubscriptionCountsResponse,
  UnreadTotalsDto,
} from './sidebar-totals';

/** One saved search an entry belongs to, as embedded on the entry itself
 *  (#1118). Carries its own `slug` and `term` so a pill needs no lookup
 *  against the sidebar's saved-search list to render or link. */
export interface SavedSearchMembershipDto {
  id: number;
  slug: string;
  term: string;
}

/** The Trending story an entry is part of, with the number of entries on the story's page (#3205). */
export interface EntryStoryDto {
  id: number;
  entryCount: number;
}

/** Whether a tag lets its feeds into each surface; switching one off overrides the feeds' own flags. */
export interface TagInclusion {
  includeInAllItems: boolean;
  includeInForYou: boolean;
  includeInYourStream: boolean;
  includeInSavedSearches: boolean;
  includeInTrending: boolean;
}

export interface TagDto extends TagInclusion {
  id: number;
  name: string;
  color: string | null;
  icon: string | null;
  /** The tag's order among its siblings: roots among roots, children within their parent. */
  position: number;
  /** The parent tag's id, or null for a root. One level deep (#1736). */
  parentId: number | null;
}

/** The sidebar's view of a saved search: the badge reads `unreadCount`. The
 *  store derives it from the wire's id set, dropping an entry the moment it is
 *  read, so the count falls without another round-trip (#645). */
export interface SavedSearchDto {
  id: number;
  /** Stable URL slug ("<id>-<term slug>"); the reader routes to this search by it. */
  slug: string;
  /** The bare search term — no trailing whole-word space, no wrapping phrase quotes. */
  term: string;
  /** True when the saved search matches whole words only. */
  wholeWord: boolean;
  /** True when the saved search matches one exact phrase (a quoted query). */
  phrase: boolean;
  /** Reserved for a future sidebar reorder; unused in v1. */
  position: number;
  /** Live count of unread entries matching this search. */
  unreadCount: number;
  /** Total entries matching this search, unread or not. */
  memberCount: number;
  /** True when this saved search's matches are included in the email digest. */
  includeInDigest: boolean;
}

/** The API shape of a saved search. It carries the ids of the unread matches
 *  rather than a bare count, so the store can drop one locally on read and
 *  reconcile the whole set on the next load() (#645). */
export interface SavedSearchWire extends Omit<SavedSearchDto, 'unreadCount'> {
  /** The ids of every unread entry that matches this search. */
  unreadEntryIds: number[];
}

/** A tag as embedded on a subscription: same shape as TagDto, but `position` is
 *  THIS feed's order within that tag (the join position), not the tag's own
 *  sidebar order. */
export type SubscriptionTagDto = TagDto;

export interface SubscriptionDto {
  id: number;
  /** The shared feed's id — the handle for scoping a refresh to this feed. */
  feedId: number;
  title: string;
  /** Absolute https favicon URL for the feed's site, or null if unresolved. */
  faviconUrl: string | null;
  customTitle: string | null;
  feedUrl: string;
  siteUrl: string | null;
  /** The feed's own description, already plain text and capped by the API. */
  description: string | null;
  /** The image the feed publishes for itself (its logo or banner), https-only,
   *  or null. Not `faviconUrl` — that is the site's icon. */
  imageUrl: string | null;
  status: 'active' | 'erroring' | 'gone';
  /** Where entries come from: 'xml' (a real RSS/Atom feed) or 'scraped'
   *  (generated from the page's article list) today; stays an open string. */
  sourceFormat: string;
  createdAt: string;
  /** When the feed was last successfully fetched (ISO), or null if never. Powers
   *  the list header's "Last refreshed" hint for a single-feed selection. */
  lastFetchedAt: string | null;
  /** When the feed last delivered content (ISO), or null if it never has.
   *  With `status` and `consecutiveFailures`, powers the unhealthy-feeds list. */
  lastSuccessfulFetchAt: string | null;
  /** When a fetch last brought back NEW entries (ISO), or null if none ever
   *  have — distinct from `lastSuccessfulFetchAt`, which advances on every 200.
   *  The Organise row's "Updated" and its sort read this. */
  lastNewContentAt: string | null;
  /** When the scheduler may next fetch the feed (ISO), or null when there is no
   *  next run — a `gone` feed. The Organise row shows it and sorts by it. */
  nextFetchAt: string | null;
  /** The feed's current failure streak; 0 when healthy. */
  consecutiveFailures: number;
  /** The raw fetcher error for the last failed attempt, or null. Untranslated,
   *  capped at 1000 chars by the API — shown only in the health-details panel. */
  lastErrorMessage: string | null;
  /** The feed's order in the untagged "Feeds" list (ascending). */
  position: number;
  tags: SubscriptionTagDto[];
  unreadCount: number;
  /** Total entries this feed holds, unread or not. */
  entryCount: number;
  /** The last entry to arrive, null for none. It moves with every arrival; the count of a feed at its cap does not. */
  newestEntryId: number | null;
  /** False excludes this feed's unread from the All-items badge and list. */
  includeInAllItems: boolean;
  /** False excludes this feed's entries from For-you recommendations. */
  includeInForYou: boolean;
  /** False excludes this feed's entries from Your stream. */
  includeInYourStream: boolean;
  /** False excludes this feed's entries from saved-search matches and counts. */
  includeInSavedSearches: boolean;
  /** False keeps this feed's shares out of Trending. */
  includeInTrending: boolean;
  /** Shared by every subscriber; null until a refresh guesses it, and always for a social timeline. */
  language: FeedLanguage | null;
  /** False for a social timeline or a saved feed, which mix languages and have none of their own. */
  languageEditable: boolean;
  /** Set for a private timeline, list or custom feed of a connected account (#1599); null for any other feed. */
  social: SocialFeedRefDto | null;
}

/** The sidebar bootstrap payload: the feed list plus the totals shown as badges on the
 *  Favorites/Kept/Shared/Liked/Recently-read nav items. */
export interface SubscriptionsResponse extends SidebarTotalsDto {
  subscriptions: SubscriptionDto[];
  socialAccounts: SocialAccountRefDto[];
  lemmyHosts: string[];
}

/** One playable or downloadable enclosure the feed declared (#906). */
export interface EntryAttachmentDto {
  url: string;
  mimeType?: string;
  durationInSeconds?: number;
  sizeInBytes?: number;
  title?: string;
}

/** One declared-width rendition of an entry's lead picture (#1330). */
export interface ImageRenditionDto {
  url: string;
  width: number;
}

export type EntryShare = 'link' | 'media' | 'quote';

export type CommentsLoad = 'auto' | 'manual';

export interface EntryDto {
  id: number;
  /** The item behind every feed copy of one social post; null for an article or a post no rule claims (#2404). */
  canonicalItemId: number | null;
  title: string;
  url: string | null;
  author: string | null;
  /** The author's handle on a social network, as a rule for an account matches it (`ada@lemmy.world`). */
  authorHandle: string | null;
  summary: string | null;
  /** Plain-text dek the server derives from the summary or the body — never
   *  null, unlike them (#1100). */
  excerpt: string;
  /** Absolute image URL the feed supplied, or null. Persisted server-side. */
  imageUrl: string | null;
  /** Dimensions AS DECLARED by the feed. Null means unknown, not square. */
  imageWidth: number | null;
  imageHeight: number | null;
  /** The shown picture's width / height when the file letterboxes it — a YouTube
   *  Short's 4:3 thumbnail holds a 9:16 cover — else null: the file is the picture. */
  imageAspectRatio: number | null;
  /** The same picture at each width the feed declared, for `srcset` (#1330): one rendition
   *  per URL and per width, narrowest first; empty when the feed declared no ladder. */
  imageRenditions: ImageRenditionDto[];
  /** Visual media the feed declared, lead image first (#906). Always sent by
   *  the API, empty when the feed declared none. Dimensions are as declared;
   *  missing fields are absent. No view consumes it yet. */
  media: EntryMediumDto[];
  /** Playable or downloadable enclosures the feed declared — podcast audio,
   *  video, other files (#906). Always sent by the API, empty when none. */
  attachments: EntryAttachmentDto[];
  /** Feed-declared category labels, in declared order (#953). Always sent by
   *  the API, empty when the feed declared none. */
  categories: string[];
  publishedAt: string | null;
  createdAt: string;
  subscriptionId: number;
  source: string;
  /** Who posted it when that is someone other than the feed: a private feed's author, a profile feed's person. */
  poster: { name: string; url: string | null; imageUrl: string | null } | null;
  /** A Lemmy post's community, when the feed it sits in is not that community's own. */
  community: { name: string; url: string } | null;
  /** Absolute https favicon URL for the entry's feed, or null if unresolved. */
  faviconUrl: string | null;
  isHidden: boolean;
  isFavorite: boolean;
  isKept: boolean;
  keptAt?: string | null;
  isShared: boolean;
  /** One-way: the user actively opened this entry at least once (#307). */
  isViewed: boolean;
  /** The reader's labels on this entry, in the order of Labels. */
  labels: LabelPill[];
  /** The nocookie player of the YouTube Short the entry links (`…/embed/<id>#shorts`); null for any other entry. */
  shortPlayerUrl: string | null;
  /** The feed gave no title (a Mastodon or Bluesky post); `title` was derived from the text (#1495). */
  titleDerived: boolean;
  /** What the entry shares, so it takes the link, media or quote card; null for an article (#1524). */
  share: EntryShare | null;
  /** Preview cards for the links a post shares, in the order the post names them (#1502). */
  linkCards: LinkCardDto[];
  /** The author's own replies continuing the post, at most four, oldest first (#1668). */
  thread: ThreadPostDto[];
  /** The posts in the whole thread, the root and replies not in `thread` included (#2269). */
  threadLength: number;
  /** The quoted post of a `quote` share; null otherwise (#1612). */
  quote: QuotedPostDto | null;
  /** The post's cards or embed are still being filled in; `POST /api/entries/complete` finishes it (#1502). */
  pending: boolean;
  /** The entry's post on a network the reader has an account on, and whether they liked it there; null for an
   *  article or a post on a network without an account (#1600). */
  social: EntrySocialDto | null;
  /** The reader's own like, kept here; a network like lives in `social.isLiked` (#2587). */
  isLiked: boolean;
  /** The entry's discussion page — Reddit thread, HN item — or null. */
  discussionUrl: string | null;
  discussionHomeUrl: string | null;
  /** Whether the entry has a comments feed, and whether it loads without a click. */
  comments: CommentsLoad | null;
  /** A Lemmy post's vote score, 0 and negatives included; null on every other source (#2217). */
  score: number | null;
  /** The linked Lemmy account's vote on this post; null when it is not a Lemmy post or no account is linked */
  myVote: VoteValue | null;
  isOwnLemmyPost: boolean;
  /** A Lemmy, Bluesky or Mastodon post's comment count; null on every other source (#2217, #2348). */
  commentCount: number | null;
  /** A Bluesky or Mastodon post's like count as last fetched; null on every other source (#2362). */
  likeCount: number | null;
  /** Why the recommender picked this entry; set only on for-you results. */
  recommendationReason?: string | null;
  /** The model's 0-1000 score for this entry (0-100 before #403); present on
   *  for-you results whenever the reason is, because one setting sends both
   *  (#576). Null on rows written before the column existed. */
  recommendationScore?: number | null;
  /** The recommendation run this entry belongs to; set only on for-you results.
   *  Consecutive entries with different runIds mark a run boundary (#348). */
  runId?: number;
  /** When that run generated (ISO, RFC 3339); set only on for-you results. Drives
   *  the run-boundary divider's "Generated ..." label (#348). */
  runGeneratedAt?: string;
  /** Owned saved searches this entry is a member of, in sidebar order. Always
   *  sent by the API; empty when the entry matches none. Drives the pills. */
  savedSearches?: SavedSearchMembershipDto[];
  /** Null for an entry in no story, or alone in its story. */
  story: EntryStoryDto | null;
  /** Other copies of this article the reader also subscribes to, in this
   *  list's scope. Set by the API's collapse; empty for a non-duplicated row. */
  duplicates?: EntryDto[];
  /** Your stream's posts that share this row's article, folded under it (#2698); empty on every other list. */
  foldedShares?: EntryDto[];
  /** Only on a followed story's row (#2272): when it, or the latest copy of it the reader sees, joined the story. */
  joinedAt?: string;
  /** Only on a story's row (#3306): the date its new sources are counted by, the published one or the fetch. */
  effectiveAt?: string;
  /** Client-only: the row's per-user state has answered, or given up asking; until then it shows neutral (#2779). */
  stateLoaded: boolean;
}

/** The site an entry's URL lives on, when that is not its feed's own site. */
export interface ArticleSiteDto {
  name: string;
  url: string;
  iconUrl: string | null;
}

/** The `/api/entries/{id}` detail shape: every list field plus the full body,
 *  which the list endpoints omit to keep pages small (#1100), its chapters (#1808) and transcript (#1809). */
export interface EntryDetailDto extends EntryDto {
  articleSite: ArticleSiteDto | null;
  contentHtml: string | null;
  chapters: ChapterDto[] | null;
  transcript: TranscriptDto | null;
}

export interface EntriesPage {
  entries: EntryDto[];
  nextCursor: string | null;
  /** Words the search engine actually matched — present only on a search response,
   *  empty when the LIKE fallback answered instead (no engine, or it was momentarily
   *  unreachable). The typo-tolerant engine can match rows the literal term never
   *  appears in, so highlighting must prefer this over splitting the typed term. */
  matchedWords?: string[];
}

/** How far a refresh RUN has got, straight from the server.
 *
 *  Run-wide, across every slice — which is why no client computes it. A slice's own
 *  counters describe that slice, and only the server sees the run (#721). */
export interface RefreshProgress {
  /** Feeds this run has taken to an outcome. */
  done: number;
  /** What the run has to do: `done` plus what is still due. */
  total: number;
}

export interface RefreshReport {
  status: 'busy' | 'partial' | 'completed' | 'aborted';
  progress: RefreshProgress;
  fetched: number;
  notModified: number;
  failed: number;
  /** Feeds the site rationed. Healthy, and asked again shortly — not failures. */
  throttled: number;
  skippedForBudget: number;
  remaining: number;
  pruned: number;
}

export interface SubscribeResult {
  subscription: SubscriptionDto;
}

export type EntryView =
  | 'all'
  | 'unread'
  | 'favorites'
  | 'kept'
  | 'labeled'
  | 'shared'
  | 'liked'
  | 'viewed'
  | 'for-you'
  | 'your-stream'
  | 'saved-searches'
  | 'trending';

export type ListOrder = 'newest' | 'oldest';

/** A resolved selection the entry list turns into query params. */
export interface EntryQuery {
  view: EntryView;
  subscription?: number;
  tag?: number;
  /** A network's combined view: every feed of that network, private and profile alike. */
  network?: SocialNetworkName;
  feedKind?: NetworkFeedKind;
  /** A sidebar section's combined view: every tagged feed, or every untagged non-social one. */
  group?: FeedGroupName;
  /** Views that cannot express "only unread" through `view=unread` carry the
   *  refinement as a flag beside their own view or search term. */
  unread?: boolean;
  /** Presence selects the search endpoint instead of the main list. */
  q?: string;
  /** Set only for a single saved search: fetch its members from the membership table. */
  savedSearchId?: number;
  /** Set only for a favorites, kept or labels list that is narrowed (#2581). */
  label?: LabelFilter;
  /** Set only for a Trending story's list: fetch the story's entries. */
  storyId?: number;
  /** Absent means newest first, the API's own default. */
  order?: ListOrder;
  /** Only the Trending list carries one. */
  window?: TrendingWindow;
}

/** The scopes `POST /api/entries/mark-read` accepts. A search is deliberately NOT one of them: it has its own
 *  endpoint, and widening this union would let `markRead` type-check a search against a request the backend
 *  rejects. See `MarkReadTarget` in query/mark-read-target.ts. */
export type MarkReadScope = 'all' | 'feed' | 'tag' | 'network' | 'group';

export interface EntryStatePatch {
  isHidden?: boolean;
  isFavorite?: boolean;
  isKept?: boolean;
  isShared?: boolean;
  isViewed?: boolean;
}

/** Body for POST /api/tags and PATCH /api/tags/{id}. */
export interface TagInput {
  name: string;
  color: string | null;
  icon: string | null;
  parentId: number | null;
}

/** Body for PATCH /api/tags/{id}: the whole `TagInput`, and only the inclusion flags that change. */
export type TagUpdate = TagInput & Partial<TagInclusion>;

/** Body for PATCH /api/subscriptions/{id}. Replaces the whole tag set. Omitted
 *  flags leave the server's current value unchanged. */
export interface SubscriptionUpdate {
  customTitle: string | null;
  tagIds: number[];
  includeInAllItems?: boolean;
  includeInForYou?: boolean;
  includeInYourStream?: boolean;
  includeInSavedSearches?: boolean;
  includeInTrending?: boolean;
  /** Absent leaves the feed's language as it is. */
  language?: FeedLanguageChoice;
}

/** A drag of one feed between the sidebar's lists: out of `fromTagId` and into
 *  `toTagId` at `position`. A null tag id is the untagged "Feeds" list; a null
 *  position appends. */
export interface MoveFeedToTag {
  fromTagId: number | null;
  toTagId: number | null;
  position: number | null;
}

/** Progress of a for-you recommendation run (POST/GET /api/recommendations/runs*). */
export interface RecommendationRunReport {
  status: 'none' | 'pending' | 'running' | 'completed' | 'cancelled' | 'failed';
  batchesTotal: number | null;
  batchesDone: number;
  error: string | null;
  /** True when a live worker owns execution and a tick is a pure status read;
   *  false when the client's own poll loop is doing the work (#308 regime). */
  background: boolean;
  /** True only when an advance came back busy and the worker-presence read was
   *  stale: a lock held with nobody beating. Optional for older-backend
   *  responses; treat an absent value as false (#439). */
  readonly waitingForLock?: boolean;
  /** True while a pending run waits for its profile to be built. Optional for older-backend responses. */
  readonly waitingForProfile?: boolean;
  /** True when a failed run would continue on resume; a run that failed before its snapshot, or a run
   *  on a scoring model without a profile, would not. Optional for older-backend responses. */
  readonly resumable?: boolean;
  /** Bytes of the in-flight provider answer received so far this call; 0
   *  between calls, since the server resets the counter when a call ends. */
  streamedChars: number;
  /** True once the first scored batch request has started. The ETA and its
   * time-based bar stay in their honest-start state until this signal arrives
   * from the server (#668). */
  firstBatchStarted?: boolean;
  /** Whole seconds the run has been going, computed on the server's clock;
   *  null when there is no run. The client keeps it live between polls with a
   *  local monotonic delta rather than re-subtracting server time. */
  elapsedSeconds: number | null;
  /** Whole seconds the run is still expected to need, phase-weighted from the
   *  account's history, computed server-side (#638). Null with no run, or no
   *  history to learn from yet — the client shows a blank, never a guess.
   *  Optional for older-backend responses; ticks down locally like `elapsedSeconds`. */
  readonly etaSeconds?: number | null;
  /** The finished batches' share of the predicted run time, phase-weighted like the ETA so a long last step keeps
   *  its weight. Null without history; optional for older-backend responses. */
  readonly finishedShare?: number | null;
  /** The surviving for-you list's own summary: total, last-generated time, and the
   *  generating run. Describes the *list* not this run — a failed run still carries
   *  the previous list's data; `newestRunId` lets the reader suppress that run's
   *  divider by identity (#348). */
  forYou: {
    totalCount: number;
    generatedAt: string | null;
    newestRunId: number | null;
  };
}
