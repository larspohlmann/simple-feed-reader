// Shared reader-endpoint fixtures for the article e2e specs.
import type { Page } from '@playwright/test';
import type {
  ChapterDto,
  EntryDto,
  ReaderArticle,
  SavedSearchWire,
  SubscriptionDto,
  SubscriptionsResponse,
  UnreadTotalsDto,
} from '../../src/app/reader/models';
import type { NotificationCountDto } from '../../src/app/reader/notifications/notification.models';
import type { TrackDetails } from '../../src/app/reader/audio/audio-track';
import {
  NO_YOUR_STREAM_TALLY,
  YourStreamTallyDto,
} from '../../src/app/reader/state/your-stream-tally';
import type { EntryDetailResponse } from '../../src/app/reader/state/completed-entry';
import { pickEntryState } from '../../src/app/reader/state/entry-state';
import { anEntry } from '../../src/testing/entry-testing';
import { aReaderArticle } from '../../src/testing/reader-content-testing';
import { aSubscription } from '../../src/testing/subscription-testing';
import { stubAuthToken } from './auth';

/** Reasons the backend reports when reader extraction produces no article. */
type ReaderFailureReason = 'no_url' | 'fetch' | 'unextractable' | 'empty';

/**
 * A failed `GET /api/entries/{id}/reader` body that matches the current
 * contract. Since #592 both heroes ride on both branches (see backend
 * `ReaderJson`), so the client reads `originalHero` whatever the status. A stub
 * that omits it leaves the field undefined and the reader view's `hero` computed
 * throws on `.url` — the article then hangs on "Loading…" with empty content.
 * Kept in one place so every article spec forces the same, contract-true shape
 * and the six copies can never drift from the DTO one at a time again.
 */
export function readerFailedJson(reason: ReaderFailureReason = 'fetch') {
  return { status: 'failed' as const, url: null, reason, readerHero: null, originalHero: null };
}

/** A `POST /api/reader` body: the page the link reader shows for `url`. */
export function linkedPageJson(
  url: string,
  overrides: Partial<Omit<ReaderArticle, 'url'>> = {},
): ReaderArticle {
  return aReaderArticle({
    title: 'The linked page',
    siteName: 'news.test',
    contentHtml: '<p>Linked page body</p>',
    extractedAt: '2026-08-01T12:50:34+00:00',
    ...overrides,
    url,
  });
}

/** Steps back from the page on top to the one it was opened from. */
export async function goBackToArticle(page: Page): Promise<void> {
  await page
    .locator(':not(.page-covered) > :is(app-reader-view, app-link-reader) app-article-layer .bar')
    .getByRole('button', { name: 'Back to article', exact: true })
    .click();
}

/**
 * A `GET /api/saved-searches` body that matches the current contract.
 *
 * The store does not read a count off the wire — it derives one from
 * `unreadEntryIds` so a read entry drops the badge without another round-trip
 * (#645). A stub that still sends the old scalar `unreadCount` leaves that
 * array undefined, `savedSearches()` throws on `.reduce`, and the whole reader
 * shell renders empty — which reads as a layout bug three assertions later
 * rather than as a stale fixture (#718).
 *
 * Typed as `SavedSearchWire`, so the next field added to the DTO is a red
 * squiggle here instead of a runtime throw in whichever spec fills the array.
 * A spec that needs no saved searches keeps passing `[]` — that path never
 * touches the shape and never rots.
 */
export function savedSearchesJson(...savedSearches: SavedSearchWire[]) {
  return { savedSearches };
}

/** One saved search, contract-true, with the fields a spec cares about
 *  overridable. `unreadEntryIds` drives the sidebar badge. */
export function savedSearchWire(overrides: Partial<SavedSearchWire> = {}): SavedSearchWire {
  const merged = {
    id: 1,
    term: 'number',
    wholeWord: false,
    phrase: false,
    position: 0,
    unreadEntryIds: [1, 2, 3, 4, 5],
    memberCount: 5,
    includeInDigest: false,
    ...overrides,
  };
  return { ...merged, slug: overrides.slug ?? `${merged.id}-${merged.term}` };
}

/** A signed-in account with one feed and empty lists: every API read the reader
 *  shell boots with, stubbed, so a list-header spec needs no Docker data. */
export async function stubOneFeedReader(
  page: Page,
  feedTitle: string,
  savedSearches: SavedSearchWire[] = [],
): Promise<void> {
  await stubAuthToken(page);
  await stubOneFeedApi(page, feedTitle, savedSearches);
}

/** The shell's boot reads alone; the caller stubs the account first. */
export async function stubOneFeedApi(
  page: Page,
  feedTitle: string,
  savedSearches: SavedSearchWire[] = [],
): Promise<void> {
  const json = (body: unknown) => (route: { fulfill: (response: { json: unknown }) => unknown }) =>
    route.fulfill({ json: body });

  await page.route(/\/api\/subscriptions(?:[?#]|$)/, json(oneFeedJson(feedTitle)));
  await page.route(/\/api\/tags(?:[?#]|$)/, json({ tags: [] }));
  await page.route(/\/api\/entries(?:[?#]|$)/, json({ entries: [], nextCursor: null }));
  await page.route('**/api/version**', json({ version: 'dev' }));
  await page.route('**/api/recommendations/**', json({ run: null }));
  await stubFeatureCounts(page);
  await page.route(/\/api\/saved-searches(?:[?#]|$)/, json(savedSearchesJson(...savedSearches)));
  await page.route('**/api/youtube/videos/**', json(NOTHING_KNOWN_OF_EMBED));
  await page.route('**/api/soundcloud/tracks/**', json(NOTHING_KNOWN_OF_EMBED));
}

/** A change marker that has moved at every read, so each poll tick fetches the counts. */
export async function stubMovingChangeMarker(page: Page): Promise<void> {
  let reads = 0;
  await page.route('**/shared/change-marker.json**', (route) =>
    route.fulfill({ contentType: 'application/json', body: `{"moved":${++reads}}` }),
  );
}

/** The For you, Your stream and notification counts, each on its own endpoint. Call it after any
 *  broader route that would swallow them: the last registered route answers. */
export async function stubFeatureCounts(
  page: Page,
  {
    forYou = 0,
    yourStream = NO_YOUR_STREAM_TALLY,
    notifications = [],
  }: {
    forYou?: number;
    yourStream?: YourStreamTallyDto;
    notifications?: NotificationCountDto[];
  } = {},
): Promise<void> {
  await page.route('**/api/recommendations/count', (route) =>
    route.fulfill({ json: { unreadCount: forYou } }),
  );
  await page.route('**/api/entries/your-stream/count', (route) =>
    route.fulfill({ json: yourStream }),
  );
  await page.route('**/api/me/notifications/count', (route) =>
    route.fulfill({ json: { networks: notifications } }),
  );
}

const NOTHING_KNOWN_OF_EMBED: TrackDetails = {
  title: null,
  durationSeconds: null,
  chapters: [],
  artworkUrl: null,
};

/** One list entry, contract-true, with the fields a spec cares about overridable. */
export function entryWire(overrides: Partial<EntryDto> & Pick<EntryDto, 'id'>): EntryDto {
  return anEntry({
    title: `Fixture entry ${overrides.id}`,
    url: `https://fixtures.invalid/${overrides.id}`,
    summary: 'A fixture summary, long enough to give the row some height.',
    excerpt: 'Fixture body.',
    publishedAt: '2026-08-01T12:50:34+00:00',
    createdAt: '2026-08-01T12:50:34+00:00',
    source: 'Fixture feed',
    ...overrides,
  });
}

/** A `GET /api/entries/{id}` body: the list entry plus its full article (#1100), and what completing it
 *  filled in (#1551). */
export function entryDetailJson(
  entry: EntryDto,
  contentHtml: string,
  chapters: ChapterDto[] | null = null,
): EntryDetailResponse {
  const { id, pending, summary, excerpt, imageUrl, imageWidth, imageHeight } = entry;
  const { imageRenditions, media, linkCards, thread, threadLength, share } = entry;
  const completed = { id, pending, summary, excerpt, imageUrl, imageWidth, imageHeight };
  return {
    entry: { ...entry, contentHtml, chapters, transcript: null, articleSite: null },
    completed: {
      ...completed,
      imageRenditions,
      media,
      linkCards,
      thread,
      threadLength,
      share,
      quote: entry.quote ?? null,
    },
    aiSummary: null,
  };
}

/** Typed so a field the shell reads but a stub misses is a compile error, not a blank reader. */
export function subscriptionsJson(
  subscriptions: SubscriptionDto[],
  totals: Partial<Omit<SubscriptionsResponse, 'subscriptions'>> = {},
): SubscriptionsResponse {
  return {
    subscriptions,
    favoritesCount: 0,
    keptCount: 0,
    sharedCount: 0,
    likedCount: 0,
    viewedCount: 0,
    socialAccounts: [],
    lemmyHosts: [],
    unreadTotals: unreadTotalsOf(subscriptions),
    ...totals,
  };
}

/** The scope totals a fixture's feeds imply, each feed counted once per scope. */
function unreadTotalsOf(subscriptions: SubscriptionDto[]): UnreadTotalsDto {
  const tagTotals = new Map<number, number>();
  for (const subscription of subscriptions) {
    for (const tag of subscription.tags) {
      tagTotals.set(tag.id, (tagTotals.get(tag.id) ?? 0) + subscription.unreadCount);
    }
  }
  return {
    allItems: subscriptions
      .filter((subscription) => subscription.includeInAllItems)
      .reduce((total, subscription) => total + subscription.unreadCount, 0),
    tags: [...tagTotals].map(([id, unreadCount]) => ({ id, unreadCount })),
    networks: [],
    groups: {
      tags: subscriptions
        .filter((subscription) => subscription.tags.length > 0)
        .reduce((total, subscription) => total + subscription.unreadCount, 0),
      feeds: subscriptions
        .filter((subscription) => subscription.tags.length === 0 && !subscription.social)
        .reduce((total, subscription) => total + subscription.unreadCount, 0),
    },
  };
}

/** A `GET /api/subscriptions` body with one feed; `overrides` reshapes that feed. */
export function oneFeedJson(
  title: string,
  overrides: Partial<SubscriptionDto> = {},
): SubscriptionsResponse {
  return subscriptionsJson([aSubscription({ title, unreadCount: 1, entryCount: 1, ...overrides })]);
}

export function countsJson(response: SubscriptionsResponse) {
  return {
    ...response,
    subscriptions: response.subscriptions.map(({ id, unreadCount, entryCount, newestEntryId }) => ({
      id,
      unreadCount,
      entryCount,
      newestEntryId,
    })),
  };
}

const statesServed = new WeakMap<Page, Map<number, EntryDto>>();

/** Answers `POST /api/entries/state` with the per-user fields of the entries a spec serves (#2779).
 *  A page's later calls add entries, so one spec can stub several lists and each is answered. */
export async function stubEntryStates(page: Page, entries: readonly EntryDto[]): Promise<void> {
  const known = statesServed.get(page) ?? new Map<number, EntryDto>();
  for (const entry of entries) known.set(entry.id, entry);
  if (statesServed.has(page)) return;
  statesServed.set(page, known);
  await page.route(
    (url) => url.pathname === '/api/entries/state',
    async (route) => {
      const { ids } = route.request().postDataJSON() as { ids: number[] };
      const states = ids.flatMap((id) => {
        const entry = known.get(id);
        return entry === undefined ? [] : [pickEntryState(entry)];
      });
      await route.fulfill({ json: { states } });
    },
  );
}

export async function stubOneArticle(page: Page, entry: EntryDto, body: string): Promise<void> {
  await stubEntryStates(page, [entry]);
  await page.route('**/api/entries/mark-read-batch', (route) => route.fulfill({ status: 204 }));
  await page.route('**/api/entries/*/reader', async (route) =>
    route.fulfill({ status: 200, json: readerFailedJson() }),
  );
  await page.route('**/api/entries/*/state', async (route) => {
    const patch = (route.request().postDataJSON() ?? {}) as Record<string, boolean>;
    await route.fulfill({
      status: 200,
      json: {
        state: {
          entryId: entry.id,
          isHidden: false,
          isFavorite: false,
          isKept: false,
          hiddenAt: null,
          ...patch,
        },
      },
    });
  });
  await page.route(`**/api/entries/${entry.id}`, async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    await route.fulfill({ status: 200, json: entryDetailJson(entry, body) });
  });
  await page.route('**/api/entries*', async (route) => {
    if (route.request().method() !== 'GET') return route.fallback();
    await route.fulfill({ status: 200, json: { entries: [entry], nextCursor: null } });
  });
}
