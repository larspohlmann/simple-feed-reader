export type AdminUserStatus =
  'pending_verification' | 'pending_approval' | 'active' | 'rejected' | 'suspended';

export interface AdminUserDto {
  id: number;
  email: string;
  status: AdminUserStatus;
  roles: string[];
  createdAt: string;
  approvedAt: string | null;
  identities: string[];
  feedsCount: number;
  tagsCount: number;
  /** null means the account has never signed in. */
  lastLoginAt: string | null;
  /** ISO 8601, or null when the account has no trial. */
  trialEndsAt: string | null;
  /** Per-user subscription cap, or null to use the global default. */
  maxSubscriptions: number | null;
}

/** Narrower sibling of {@link AdminUserDto}, not an extension: carries
 *  `locale` but not `feedsCount`/`tagsCount` (see {@link AdminUserFootprintDto}).
 *  Mirrors backend `AdminUserAccount` field-for-field. */
export interface AdminUserAccountDto {
  id: number;
  email: string;
  status: AdminUserStatus;
  roles: string[];
  locale: string;
  createdAt: string;
  approvedAt: string | null;
  /** null means the account has never signed in. */
  lastLoginAt: string | null;
  identities: string[];
}

export interface AdminUserFootprintDto {
  feedsCount: number;
  tagsCount: number;
  /** The effective per-user cap: the account's own `maxSubscriptions` when
   *  set, otherwise the global default. */
  feedsLimit: number;
  staleFeedsCount: number;
  /** Newest fetch across the account's feeds; null when it has no feeds. */
  lastRefreshAt: string | null;
  dormant: boolean;
}

/** Kept off {@link AdminUserAccountDto} because the backend detail response
 *  carries it as a sibling `limits` object, not a field on `user`. Mirrors
 *  backend `AdminUserLimits` field-for-field. */
export interface AdminUserLimitsDto {
  /** ISO 8601, or null when the account has no trial. */
  trialEndsAt: string | null;
  /** Per-user subscription cap, or null to use the global default. */
  maxSubscriptions: number | null;
}

export interface AdminUserDetailDto {
  user: AdminUserAccountDto;
  footprint: AdminUserFootprintDto;
  limits: AdminUserLimitsDto;
}

export type AdminAction = 'approve' | 'reject' | 'suspend';

export type ImportMode = 'merge' | 'replace';

/** The colour a brand-new category starts with (also the pre-#180 default). */
export const DEFAULT_CATEGORY_COLOR = '#3b82f6';

export interface AdminCatalogCategoryDto {
  id: number;
  key: string;
  name: string;
  icon: string;
  color: string;
  position: number;
  enabled: boolean;
  /** Locked rows survive an import untouched — neither overwritten nor deleted. */
  locked: boolean;
}

export interface BundledCatalogInfo {
  available: boolean;
  categories: number;
  feeds: number;
}

export interface CatalogImportCounts {
  categoriesCreated: number;
  categoriesUpdated: number;
  categoriesRemoved: number;
  feedsCreated: number;
  feedsUpdated: number;
  feedsRemoved: number;
  lockedSkipped: number;
}

export interface AdminCatalogFeedDto {
  id: number;
  categoryId: number;
  title: string;
  url: string;
  siteUrl: string | null;
  description: string | null;
  sourceFormat: string;
  position: number;
  enabled: boolean;
  /** Locked rows survive an import untouched — neither overwritten nor deleted. */
  locked: boolean;
}

export type QueueNameDto =
  | 'failed_messages'
  | 'recommendation_runs'
  | 'profile_runs'
  | 'image_verification'
  | 'share_enrichment_appview'
  | 'share_enrichment_link_cards'
  | 'share_enrichment_self_thread'
  | 'transcripts'
  | 'epub_exports'
  | 'due_feeds'
  | 'trending_builds'
  | 'story_titles';

export interface TaskBacklogDto {
  queue: QueueNameDto;
  waiting: number;
  oldestQueuedAt: string | null;
}

export type PlannedTaskNameDto =
  | 'refresh'
  | 'digests'
  | 'recommendation_runs_start'
  | 'profile_runs_start'
  | 'recommendation_runs_advance'
  | 'image_verification'
  | 'link_cards'
  | 'link_resolutions'
  | 'transcripts'
  | 'epub_exports'
  | 'profile_images'
  | 'hidden_profiles'
  | 'saved_search_memberships'
  | 'your_stream'
  | 'rules'
  | 'private_feed_sync'
  | 'notification_poll'
  | 'trending'
  | 'your_stream_words'
  | 'story_ai'
  | 'planner_statistics'
  | 'list_pages'
  | 'social_cache_prune'
  | 'digest_image_prune'
  | 'failed_message_purge'
  | 'entry_cleanup'
  | 'maintenance_tick';

export type PlannedTaskStatusDto = 'on_time' | 'late' | 'piling_up' | 'failing';

export interface PlannedTaskDto {
  task: PlannedTaskNameDto;
  status: PlannedTaskStatusDto;
  expectedSeconds: number;
  driver: 'scheduler' | 'tick' | null;
  startedAt: string | null;
  finishedAt: string | null;
  unfinished: boolean;
  keptUpAt: string | null;
  keptUpMillis: number | null;
  missedAt: string | null;
  missReason: 'no_time_left' | 'refresh_aborted' | null;
  missesSinceKeptUp: number;
  failedAt: string | null;
  failureMessage: string | null;
  backlogs: TaskBacklogDto[];
  overdue: boolean;
}

export interface StoppedDriverDto {
  driver: 'scheduler' | 'tick';
  since: string;
}

export type SelfUpdatePhase = 'idle' | 'requested' | 'running' | 'succeeded' | 'failed';

export type RedisChoice = 'undecided' | 'enabled' | 'declined';

export type RedisDecision = 'add' | 'decline';

export interface SelfUpdateStatusDto {
  updaterPresent: boolean;
  phase: SelfUpdatePhase;
  startedAt: string | null;
  finishedAt: string | null;
  exitCode: number | null;
  log: string;
  redisChoice: RedisChoice;
}
