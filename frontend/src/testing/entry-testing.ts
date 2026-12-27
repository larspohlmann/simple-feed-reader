import { EntryCommentDto, EntryCommentPostDto } from '../app/reader/entry-comment';
import { EntryDto, EntryStateDto } from '../app/reader/models';
import { QuotedPostDto } from '../app/reader/quoted-post/quoted-post';
import { LinkCardDto } from '../app/reader/link-card/link-card';
import {
  FollowedStoryDto,
  FollowedStoryWire,
  StoryArticleDto,
  StoryCard,
  TrendingStoryDto,
} from '../app/reader/trending/trending.models';

/** A plain list entry: no image, no summary, nothing marked; `overrides` name what a test is about. */
export function anEntry(overrides: Partial<EntryDto> = {}): EntryDto {
  return {
    id: 1,
    canonicalItemId: null,
    title: 'A headline',
    url: null,
    author: null,
    authorHandle: null,
    summary: null,
    excerpt: '',
    imageUrl: null,
    imageWidth: null,
    imageHeight: null,
    imageAspectRatio: null,
    imageRenditions: [],
    media: [],
    attachments: [],
    categories: [],
    publishedAt: null,
    createdAt: '2026-08-01T12:00:00Z',
    subscriptionId: 1,
    source: 'A feed',
    poster: null,
    community: null,
    faviconUrl: null,
    isHidden: false,
    isFavorite: false,
    isKept: false,
    keptAt: null,
    isLiked: false,
    isShared: false,
    isViewed: false,
    story: null,
    labels: [],
    shortPlayerUrl: null,
    titleDerived: false,
    share: null,
    linkCards: [],
    thread: [],
    threadLength: (overrides.thread?.length ?? 0) + 1,
    quote: null,
    pending: false,
    social: null,
    discussionUrl: null,
    discussionHomeUrl: null,
    comments: null,
    score: null,
    myVote: null,
    isOwnLemmyPost: false,
    commentCount: null,
    likeCount: null,
    stateLoaded: true,
    ...overrides,
  };
}

/** What `POST /api/entries/state` answers for an entry with nothing marked; `overrides` name what a test is about. */
export function anEntryState(overrides: Partial<EntryStateDto> = {}): EntryStateDto {
  return {
    id: 1,
    isFavorite: false,
    isKept: false,
    keptAt: null,
    isLiked: false,
    isShared: false,
    savedSearches: [],
    story: null,
    labels: [],
    social: null,
    myVote: null,
    isOwnLemmyPost: false,
    score: null,
    likeCount: null,
    commentCount: null,
    ...overrides,
  };
}

/** A Trending article with no sharing posts; `overrides` name what a test is about. */
export function aStoryArticle(overrides: Partial<StoryArticleDto> = {}): StoryArticleDto {
  return { ...anEntry(), shares: [], ...overrides };
}

/** A story card nobody follows (#2447); `overrides` name what a test is about. */
export function aStoryCard(overrides: Partial<StoryCard> = {}): StoryCard {
  return {
    id: 1,
    title: 'Harbour authority approves the tidal barrier',
    synopsis: null,
    followed: false,
    outletCount: 2,
    shareCount: 0,
    memberCount: 2,
    createdAt: '2026-11-20T08:00:00+00:00',
    lastAddedAt: '2026-11-21T08:00:00+00:00',
    rising: false,
    newSourceCount: 0,
    newSourcesSince: '2026-11-21T08:00:00+00:00',
    ...overrides,
  };
}

/** A one-article Trending story nobody follows (#2017, #2128, #2328); `overrides` name what a test is about. */
export function aStory(overrides: Partial<TrendingStoryDto> = {}): TrendingStoryDto {
  const articles = overrides.articles ?? [aStoryArticle()];
  return {
    ...aStoryCard(),
    viewed: false,
    leadEntryId: articles[0].id,
    articles,
    posts: [],
    ...overrides,
  };
}

/** A followed story as the server sends it, with nothing new or unread. */
export function aFollowedStoryWire(overrides: Partial<FollowedStoryWire> = {}): FollowedStoryWire {
  return {
    id: 1,
    headline: 'A followed story',
    unreadEntryIds: [],
    newEntryIds: [],
    quiet: false,
    lastJoinedAt: '2026-11-16T10:00:00+00:00',
    includeInDigest: false,
    ...overrides,
  };
}

/** A followed story as the store hands it to the sidebar, with nothing new or unread. */
export function aFollowedStory(overrides: Partial<FollowedStoryDto> = {}): FollowedStoryDto {
  const { unreadEntryIds, newEntryIds, ...story } = aFollowedStoryWire();
  return {
    ...story,
    unreadCount: unreadEntryIds.length,
    newCount: newEntryIds.length,
    ...overrides,
  };
}

export function aQuotedPost(overrides: Partial<QuotedPostDto> = {}): QuotedPostDto {
  return {
    url: 'https://bsky.app/profile/quoted.bsky.social/post/3kq',
    authorName: 'Quoted Person',
    authorHandle: 'quoted.bsky.social',
    authorAvatarUrl: null,
    postedAt: '2026-10-13T21:07:00+00:00',
    text: 'Quoted text.',
    media: [],
    nestedQuote: null,
    linkCard: null,
    ...overrides,
  };
}

export const A_READER_TOKEN = 'a'.repeat(43);

/** A shared link's preview card with no description and no image. */
export function aLinkCard(overrides: Partial<LinkCardDto> = {}): LinkCardDto {
  return {
    url: 'https://news.test/story',
    title: 'A shared story',
    description: null,
    imageUrl: null,
    siteName: 'news.test',
    readerToken: A_READER_TOKEN,
    ...overrides,
  };
}

export function aCommentPost(overrides: Partial<EntryCommentPostDto> = {}): EntryCommentPostDto {
  return {
    address: 'at://did:plc:ann/app.bsky.feed.post/2',
    counts: { likes: 0, reposts: 0, replies: 0, quotes: null },
    isLiked: false,
    isReposted: false,
    canRepost: true,
    canReply: true,
    canQuote: true,
    isOwn: false,
    ...overrides,
  };
}

export function anEntryComment(overrides: Partial<EntryCommentDto> = {}): EntryCommentDto {
  return {
    author: null,
    authorHandle: null,
    authorUrl: null,
    authorAvatarUrl: null,
    url: null,
    publishedAt: null,
    html: '<p>x</p>',
    byEntryAuthor: false,
    depth: 0,
    score: null,
    media: [],
    linkCard: null,
    quote: null,
    post: null,
    vote: null,
    ...overrides,
  };
}
