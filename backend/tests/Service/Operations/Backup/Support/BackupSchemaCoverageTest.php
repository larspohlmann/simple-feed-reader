<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Support;

use App\Entity\ActionToken;
use App\Entity\AiProviderSettings;
use App\Entity\ArticleSummary;
use App\Entity\CanonicalItem;
use App\Entity\CatalogCategory;
use App\Entity\CatalogFeed;
use App\Entity\Category;
use App\Entity\DigestSettings;
use App\Entity\DiscussionVote;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRemoval;
use App\Entity\EntryLabelRule;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\EntryTranscript;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\FeedDirectoryScope;
use App\Entity\GrafanaSettings;
use App\Entity\InstanceSetting;
use App\Entity\KnownSocialCollection;
use App\Entity\Label;
use App\Entity\LemmyPost;
use App\Entity\MailSendFailure;
use App\Entity\MailServerSettings;
use App\Entity\MutedEntry;
use App\Entity\NetworkExclusion;
use App\Entity\OpenedPage;
use App\Entity\PlannedTaskRun;
use App\Entity\PrivateFeedSyncChange;
use App\Entity\ProfileRun;
use App\Entity\ProxyServerSettings;
use App\Entity\ReadingSettings;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\RecommendationRunLog;
use App\Entity\RecommendationSettings;
use App\Entity\RetentionSetting;
use App\Entity\Rule;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\SharedLink;
use App\Entity\SharedLinkResolution;
use App\Entity\ShareEnrichment;
use App\Entity\SharingSettings;
use App\Entity\SocialAccount;
use App\Entity\SocialFeed;
use App\Entity\SocialLike;
use App\Entity\SocialNotification;
use App\Entity\SocialNotificationPoll;
use App\Entity\StoryAiRun;
use App\Entity\StorySettings;
use App\Entity\Subscription;
use App\Entity\SubscriptionDay;
use App\Entity\SubscriptionTag;
use App\Entity\SummaryRun;
use App\Entity\SummarySettings;
use App\Entity\Tag;
use App\Entity\TrendingEntryAnalysis;
use App\Entity\TrendingSnapshot;
use App\Entity\TrendingStory;
use App\Entity\TrendingStoryEntry;
use App\Entity\TrendingStoryFollow;
use App\Entity\TrendingStoryHide;
use App\Entity\TrendingStoryPlacement;
use App\Entity\User;
use App\Entity\UserChange;
use App\Entity\UserIdentity;
use App\Entity\UserPasskey;
use App\Entity\WorkerHeartbeat;
use App\Entity\YourStreamEntry;
use App\Entity\YourStreamSettings;
use App\Entity\YourStreamState;
use App\Entity\YourStreamWord;
use App\Service\Operations\Backup\AccountBackupExporter;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Tests\DbTestCase;
use App\Tests\Support\BackupFieldDeclarations;
use App\Tests\Support\FullyPopulatedAccount;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Couples the backup format to the ORM mapping: a column added to a backed-up table reaches neither the exporter nor
 * the line DTOs unless someone remembers, and a nullable one is lost silently (#556). Only mapped columns are seen;
 * an unmapped one holds no user data by construction.
 */
final class BackupSchemaCoverageTest extends DbTestCase
{
    /**
     * Every entity's surrogate key. A backup is identity-free by design — the
     * restore assigns new ids — so listing `id` nine times would be noise.
     */
    private const array UNIVERSALLY_SKIPPED = ['id'];

    /**
     * A restore writes into the account that is signed in, so no line names an
     * owner. It could not: an owner in the file would be an owner the user
     * picked.
     */
    private const string OWNER_IS_THE_RESTORING_ACCOUNT = 'The owning account. A restore writes into '
        . 'the signed-in account, so no line names an owner — an owner read from the file would be '
        . 'one the user chose for themselves.';

    private const string DIGEST_BACKUP_NOT_YET_WIRED = 'Email digest configuration, added ahead of '
        . 'the backup format\'s support for it. A later task of the digest plan (#636) carries it.';

    /** The line discriminator, written on every kind and naming no field. */
    private const array EVERY_LINE = ['kind'];

    /**
     * Keys null on some lines by nature; the populated account must still export at least one non-null value for
     * each, so the key is proven without excusing it.
     */
    private const array NULL_ON_SOME_LINES = [
        BackupSchema::KIND_TAG => ['parent' => 'A root tag has no parent; the child tag proves the key.'],
        BackupSchema::KIND_LABEL => [
            'color' => 'An unstyled label has no colour; the styled label proves the key.',
            'icon' => 'An unstyled label has no icon; the styled label proves the key.',
        ],
    ];

    /**
     * The keys no entity declaration claims, per kind, so the header's `createdAt` does not license a `createdAt` on
     * another line.
     */
    private const array FILE_SCAFFOLDING = [
        BackupSchema::KIND_HEADER => [
            'schemaVersion', 'createdAt', 'sourceUrl', 'sourceEmail', 'backupId', 'part', 'parts',
            'totals', 'totals.entries', 'totals.entryStates',
        ],
        BackupSchema::KIND_FOOTER => [
            'counts', 'counts.tag', 'counts.label', 'counts.savedSearch', 'counts.feed', 'counts.subscription',
            'counts.entry', 'counts.entryState', 'counts.entryShare',
        ],
    ];

    /** Lists of value objects, not entities, per kind: their subkeys are claimed here, dotted under the list's key. */
    private const array NESTED_VALUE_OBJECTS = [
        BackupSchema::KIND_ENTRY => [
            'media' => ['url', 'kind', 'width', 'height', 'previewImageUrl'],
            'attachments' => ['url', 'mimeType', 'durationInSeconds', 'sizeInBytes', 'title'],
            'chapters' => ['startSeconds', 'title'],
            'imageRenditions' => ['url', 'width'],
        ],
    ];

    /**
     * Rows that belong to the instance, not to any one account. A field added
     * to one of these cannot produce the failure this test guards against,
     * because no per-account projection of them exists.
     */
    private const array INSTANCE_SCOPED = [
        InstanceSetting::class => 'Instance-wide configuration, identical for every account.',
        ProxyServerSettings::class => 'The instance\'s egress configuration (#490); an operator setting.',
        GrafanaSettings::class => 'The instance\'s Grafana/Loki wiring (#983); an operator setting.',
        RetentionSetting::class => 'The instance\'s retention windows (#1645); an operator setting.',
        MailServerSettings::class => 'The instance\'s outgoing-mail transport and identity (#834); an operator '
            . 'setting.',
        CatalogCategory::class => 'The shared discovery catalog, seeded per instance.',
        CatalogFeed::class => 'The shared discovery catalog, seeded per instance.',
        Category::class => 'A feed-declared category identity (#953); an entry line carries its label and '
            . 'scheme, and a restore finds or creates the row.',
        WorkerHeartbeat::class => 'Liveness telemetry for the "For you" run drivers, one row per '
            . 'RecommendationDriverKind.',
        PlannedTaskRun::class => 'When each planned task last ran, kept up, missed or failed (#2923); '
            . 'operational telemetry, rewritten on every run.',
        MailSendFailure::class => 'The instance\'s automated-mail failure log (#882); operational telemetry, '
            . 'cleared on the next successful send.',
        ShareEnrichment::class => 'The instance\'s queue of entries whose embed or link cards are still to come '
            . '(#1499, #1502, #1524); instance data, not the reader\'s.',
        CanonicalItem::class => 'The row every copy of a social post shares, with its score and counts (#2404); '
            . 'a restore, like ingest, finds or creates it again for each copy it writes.',
        LemmyPost::class => 'A Lemmy post\'s community (#2347), rewritten on every fetch while its feed '
            . 'still lists the post; a restored one would be stale before the reader saw it.',
        EntryTranscript::class => 'An episode\'s transcript, fetched from the URL its feed declares (#1809); a '
            . 'restored episode has none, since a backup carries no transcript declaration.',
        TrendingSnapshot::class => 'When a Trending window was last grouped and what it cost (#2017); regrouped from '
            . 'the entries on the next rebuild.',
        TrendingStory::class => 'A Trending story of the instance\'s latest grouping (#2017); regrouped from the '
            . 'entries on the next rebuild.',
        TrendingStoryEntry::class => 'An entry\'s membership of a Trending story (#2017); regrouped from the '
            . 'entries on the next rebuild.',
        TrendingStoryPlacement::class => 'The story a Trending window shows an entry in (#2272); regrouped from the '
            . 'entries on the next rebuild.',
        TrendingEntryAnalysis::class => 'An entry\'s headline analysis, shared by every reader\'s Trending build '
            . '(#2906); analysed again from the restored entry on the next build.',
        SharedLink::class => 'A linked article, stored once for every post that shares it (#2239); a card\'s line '
            . 'carries its preview, and a restore finds or creates the row from it.',
        SharedLinkResolution::class => 'Where a short link lands (#2236); a restore re-queues every short link it '
            . 'creates, and the worker follows it again.',
    ];

    /**
     * Account-scoped and dropped in full, declared per entity rather than per field.
     * testTheExportWritesNoKeyThatNoDeclarationClaims() is what notices one of them starting to be exported.
     */
    private const array ACCOUNT_SCOPED_WHOLLY_DROPPED = [
        AiProviderSettings::class => 'Model endpoints and API keys. A backup is a file the '
            . 'user handles and mails around; credentials do not belong in one.',
        SocialAccount::class => 'Connected Bluesky/Mastodon accounts and their sealed credentials. A backup is a file '
            . 'that leaves the server, and the credential is bound to this instance\'s key; a restore reconnects.',
        SocialFeed::class => 'Which feeds are a connected account\'s private timeline, lists and custom feeds (#1599). '
            . 'They belong to an account a backup drops; the export leaves their feeds and posts out too.',
        SocialLike::class => 'Likes given through a connected account (#1600). They belong to an account a backup '
            . 'drops, and a restore cannot give them back without it.',
        DiscussionVote::class => 'Votes cast through a connected Lemmy account (#2218). They belong to an account a '
            . 'backup drops, and a restore cannot give them back without it.',
        SocialNotification::class => 'Notifications of a connected account (#2240). They belong to an account a '
            . 'backup drops; the network keeps them, and the next poll refills them.',
        SocialNotificationPoll::class => 'When a connected account\'s notifications were last checked (#2240); '
            . 'account telemetry a backup drops.',
        KnownSocialCollection::class => 'What the hourly sync remembers of a connected account (#1666). It belongs '
            . 'to an account a backup drops.',
        PrivateFeedSyncChange::class => 'The recent automatic changes to a connected account\'s lists and feeds '
            . '(#1666); account telemetry a backup drops.',
        EpubExport::class => 'A queued or built EPUB book (#3236); a book can be exported again.',
        EpubExportArticle::class => 'The articles picked for an unfinished EPUB export (#3236); a book can be '
            . 'exported again.',
        UserIdentity::class => 'OAuth identity links — see NEVER_BACKED_UP\'s reasoning.',
        ActionToken::class => 'Short-lived, single-use verification and reset tokens.',
        SubscriptionDay::class => 'Daily new-article and read counts of a subscription (#1783); statistics '
            . 'derived from entries, not backed up; rebuilt for 30 days as far as retained articles reach.',
        RecommendationSettings::class => 'The "For you" settings — guidance prompt, learned profile, '
            . 'caps and limits, and batch size (#935). Quick to set again after a restore, and not '
            . 'worth carrying in a file the user handles and mails around.',
        StorySettings::class => 'The story writing connection and the story-titles switch (#2329). The connection '
            . 'points at an AiProviderSettings row, which a backup drops; quick to set again after a restore.',
        SummarySettings::class => 'The article-summary switch and its connection (#2886). The connection points at an '
            . 'AiProviderSettings row, which a backup drops; quick to set again after a restore.',
        ArticleSummary::class => 'The AI summaries written for articles and link-reader pages (#2886). Regenerable AI '
            . 'output, kept out of the backup by decision (Lars, 2026-12-12); written again on demand.',
        OpenedPage::class => 'The pages the reader opened by their address (#2999). Kept for 30 days to hold their '
            . 'summary, which a backup drops; an address can carry a private token, so it stays out of the file.',
        StoryAiRun::class => 'The calls and costs of the story AI tasks (#2329). Run history; meaningless once its '
            . 'stories are gone.',
        SummaryRun::class => 'The calls and costs of the AI summaries (#2886). Run history; meaningless once its '
            . 'articles are gone.',
        RecommendationRun::class => 'Run history. Regenerated by running the engine; large, and '
            . 'meaningless once its entries are gone.',
        ProfileRun::class => 'Profile generation history. Regenerated by running it; meaningless without its '
            . 'provider calls.',
        YourStreamSettings::class => 'Your stream\'s switch and precision (#2601). Quick to set again after a '
            . 'restore, as with RecommendationSettings.',
        YourStreamWord::class => 'The local word list Your stream matches entries on (#2601); derived from the '
            . 'reader\'s own articles, and rebuilt within the hour after a restore.',
        YourStreamState::class => 'The stream\'s sweep mark and build stamps (#2601); derived, and not restored: the '
            . 'first check after a restore starts the mark at the then-current ceiling, so nothing is backfilled.',
        YourStreamEntry::class => 'A derived Your stream match (#2582); a restore replaces the entries it '
            . 'points at, and the stream refills only from articles arriving after the restore.',
        RecommendationRunLog::class => 'Per-run diagnostics, tied to a run that is not restored.',
        RecommendationItem::class => 'Per-run picks, tied to a run that is not restored.',
        UserPasskey::class => 'Passkeys are bound to a device and to a relying-party id, so a '
            . 'credential restored into another account or onto another device could never '
            . 'authenticate. Exporting credential ids and public keys would widen the blast '
            . 'radius of a leaked backup file for no gain.',
        SavedSearchEntry::class => 'A derived saved-search membership row (#1116); rebuilt by the sweep, '
            . 'so a restore carries none.',
        DigestSettings::class => 'The email digest settings (#636): ' . self::DIGEST_BACKUP_NOT_YET_WIRED
            . ' The last-sent watermark is system-written; a restored one would only delay the next send.',
        TrendingStoryFollow::class => 'The Trending stories the reader follows (#2128): story ids do not survive '
            . 'a restore, which regroups Trending from the restored entries.',
        TrendingStoryHide::class => 'The Trending stories the reader hid (#2128): story ids do not survive '
            . 'a restore, which regroups Trending from the restored entries.',
        MutedEntry::class => 'Which articles a rule hides. A derived row: a restore matches every restored '
            . 'rule again, so it carries none.',
        EntryLabelRule::class => 'Which rules set a label on an article. A derived row: a restore matches every '
            . 'restored rule again, so it carries none.',
        EntryLabelRemoval::class => 'The labels the reader took off an article (#3219). A restore does not know them, '
            . 'so a rule can set such a label again.',
        UserChange::class => 'A per-reader freshness log (#2808) the caches rebuild from scratch; a restore '
            . 'never needs it.',
    ];

    /**
     * Doctrine class => [field or association => exported JSON key, or the list of keys one field is written as].
     * It lives in BackupFieldDeclarations because AccountRestorerTest proves the read half off the same list.
     */
    private const array BACKED_UP = BackupFieldDeclarations::BACKED_UP;

    /** Doctrine class => [field => why a backup leaves it behind]. */
    private const array NOT_BACKED_UP = [
        User::class => [
            'status' => 'The account\'s moderation state, decided by the sign-up flow and the '
                . 'admin. A restore runs against an account that is already active.',
            'createdAt' => 'When this instance opened the account. A restore fills an account that '
                . 'already exists rather than creating one, so the account\'s own age is not the '
                . 'file\'s to set.',
            'approvedAt' => 'An admin\'s decision on this instance, not the reader\'s data.',
            'lastLoginAt' => 'Sign-in telemetry, rewritten by the token issuer on the very next '
                . 'login. Restoring it would be stale before the user saw it.',
            'emailVerifiedAt' => 'Server-derived verification state (#636), like lastLoginAt: '
                . 'stamped by the verify-email and OIDC flows, never by the account holder. A '
                . 'restore runs against an account whose address this instance already verified '
                . 'or did not.',
            'accountLimits.trialEndsAt' => 'The instance\'s terms for this account, granted by the '
                . 'sign-up flow or by an admin.',
            'accountLimits.maxSubscriptions' => 'A per-account cap an admin grants. Carried in the '
                . 'file, it would be a quota the account holder writes for themselves.',
            'passkeyOfferAnsweredAt' => 'Interface state, not account configuration: it records that the '
                . 'one-time enrolment offer was shown and answered. A restore into a fresh account should '
                . 'let that account see the offer.',
            'activeAiProviderSettings' => 'Points at an AiProviderSettings row, which '
                . 'ACCOUNT_SCOPED_WHOLLY_DROPPED leaves out in full.',
            'recommendationSettings' => 'Points at a RecommendationSettings row, which '
                . 'ACCOUNT_SCOPED_WHOLLY_DROPPED leaves out in full (#935).',
        ],
        ReadingSettings::class => ['user' => self::OWNER_IS_THE_RESTORING_ACCOUNT],
        SharingSettings::class => ['user' => self::OWNER_IS_THE_RESTORING_ACCOUNT],
        FeedDirectoryScope::class => ['user' => self::OWNER_IS_THE_RESTORING_ACCOUNT],
        Tag::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        SavedSearch::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
            'includeInDigest' => self::DIGEST_BACKUP_NOT_YET_WIRED,
            'matchedUpToEntryId' => 'The membership sweep\'s high-water mark (#1116); a restored search '
                . 'starts at 0 and is re-swept.',
            'slug' => 'Derived: deterministically "<id>-<slug of term>" (SavedSearchSlug). A restored '
                . 'search gets a new id, so a carried-over slug would be stale; RestoreLoadPass '
                . 'regenerates it from the new id once the flush that assigns that id has run.',
        ],
        SavedSearchNetworkInclusion::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        NetworkExclusion::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        Feed::class => [
            'status' => 'Live fetch state, not the user\'s data. A restored feed starts clean.',
            'imageCheckedAt' => 'Sweep bookkeeping: unset, a restored profile feed is asked for its picture at once.',
            'network' => 'Derived from url and sourceFormat by FeedNetworkListener, which the restore\'s flush '
                . 'runs again.',
            'traits.platform' => 'Read from the feed\'s <generator> on every fetch; '
                . 'a restored feed learns it on its first refresh.',
            'etag' => 'The HTTP validator for the last body this instance fetched. A restore has '
                . 'no such body, and a carried-over validator would make the first refresh take a '
                . '304 over an empty feed.',
            'lastModified' => 'The Last-Modified half of the same conditional-request pair as '
                . 'etag, dropped for the same reason.',
            'fetchSchedule.lastFetchedAt' => 'Fetch bookkeeping owned by FeedScheduler. A restored '
                . 'feed has never been fetched by this instance.',
            'fetchSchedule.lastSuccessfulFetchAt' => 'The same bookkeeping. Carried over, it would '
                . 'report a feed as healthy before this instance had reached it once.',
            'fetchSchedule.lastNewEntryAt' => 'The same bookkeeping — when this instance last saw '
                . 'new entries. A restored feed has seen none yet, so it starts unset.',
            'fetchSchedule.nextFetchAt' => 'The scheduler\'s due stamp. Left unset so the restored '
                . 'feed is due at once, which is what a reader wants after a restore.',
            'fetchSchedule.fetchIntervalMinutes' => 'A restored feed gets a virgin schedule and is '
                . 'refreshed immediately by the client — same rule as the OPML import.',
            'fetchSchedule.consecutiveFailures' => 'A failure streak against one instance\'s '
                . 'network. Restoring it would apply another host\'s backoff to a feed this one '
                . 'has never tried.',
            'fetchSchedule.lastErrorMessage' => 'The message behind that streak, and meaningless '
                . 'once the streak itself is not carried.',
        ],
        Subscription::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        SubscriptionTag::class => [
            'subscription' => 'The back-pointer to the parent line. Every subscription line nests '
                . 'its own tag references, so a join row never has to name the subscription it '
                . 'sits under.',
        ],
        Entry::class => [
            'location.urlHash' => 'Derived: sha256 of UrlNormalizer::normalize(url), which the file '
                . 'already carries. EntryBatchInserter recomputes it on restore, so it is '
                . 'never stale and never has to be dropped from the format later.',
            'location.isShort' => 'Derived: whether url addresses a YouTube Short, which the file already '
                . 'carries. EntryBatchInserter recomputes it on restore (#3283).',
            'location.articleHash' => 'Derived: an outlet entry\'s own url hash, a post\'s first card\'s '
                . 'landing. EntryBatchInserter::keyArticles() recomputes it from the restored entries and '
                . 'cards (#2698).',
            'image.urlHash' => 'Derived: sha256 of image.url, which the file already carries. '
                . 'EntryBatchInserter recomputes it on restore, so it is never stale (#1855).',
            'image.checkedAt' => 'The time at which this instance judged the image (#1109). A '
                . 'restored image was not judged here, so the field stays empty. An empty field '
                . 'does not put the image into the check queue.',
            'image.verifyAttempts' => 'The queue marker and failure count of this instance\'s '
                . 'check. A restored image is not put into the queue. The instance shows it as '
                . 'the old instance did.',
            'discussion.commentCount' => 'A Lemmy post\'s comment count (#2217), rewritten on every fetch '
                . 'while its feed still lists the post; a restored one would be stale before the reader saw it.',
            'discussion.homeUrl' => 'A Lemmy post\'s address on the instance of the account that fetched it (#2496); '
                . 'the next timeline refresh writes it again.',
            'discussion.selfReplyCount' => 'The length of the thread whose replies, continuation entries, stay out '
                . 'of the file (#2269); a restored article shows its root post alone.',
            'canonicalItem' => 'The shared row of a social post\'s copies (#2404), which the file does not carry; '
                . 'a restore links each restored copy to it again.',
            'parent' => 'A continuation stays out of the file; a restored article shows its root post alone (#2658).',
        ],
        EntryState::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        EntryShare::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        Label::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
        ],
        EntryLabel::class => [
            'byHand' => 'Always true for a label in the file, which holds only those set by hand.',
        ],
        Rule::class => [
            'user' => self::OWNER_IS_THE_RESTORING_ACCOUNT,
            'actionTargetId' => 'The id of the label, which the file names instead.',
            'includeInDigest' => self::DIGEST_BACKUP_NOT_YET_WIRED,
            'normalizedTerm' => 'Derived from term on restore.',
            'createdAt' => 'The restore\'s own time.',
            'matchedUpToEntryId' => 'Backfill bookkeeping; a restored rule is matched again.',
            'backfillCeilingEntryId' => 'Backfill bookkeeping; a restored rule is matched again.',
        ],
    ];

    /**
     * Security boundaries; moving a field out is never a fix for a red test. The file is user-supplied, so restorable
     * roles, identities, email or passwordChangedAt would grant ROLE_ADMIN, another's login or an undone revocation.
     * Why each: docs/backup.md#7-fields-a-restore-must-never-write.
     */
    private const array NEVER_BACKED_UP = [
        User::class => [
            'roles' => 'Privilege escalation: a hand-edited backup would grant ROLE_ADMIN.',
            'email' => 'Account identity; a restore must never move an account to another address.',
            'passwordHash' => 'Credential material.',
            'passwordChangedAt' => 'Token revocation. InvalidatePasswordChangeTokensListener rejects any '
                . 'JWT whose `iat` is older than this stamp, which is the whole mechanism by '
                . 'which a password reset kills tokens already in an attacker\'s hands. A '
                . 'restorable — or nullable — stamp would let the account holder roll it back '
                . 'from a file they wrote and bring a revoked bearer token back to life, which '
                . 'is the exact attack the column was added to close.',
        ],
    ];

    /**
     * Doctrine class => the `kind` of the line its fields are written on.
     *
     * Lives in `BackupFieldDeclarations::KIND_OF` for the same reason
     * `BACKED_UP` above does.
     */
    private const array KIND_OF = BackupFieldDeclarations::KIND_OF;

    /**
     * The headings the user-facing tables live under. A dropped thing is
     * looked for under its own heading and nowhere else.
     */
    private const string SECTION_INSTANCE_SCOPED = '### 6.1';
    private const string SECTION_WHOLLY_DROPPED = '### 6.2';
    private const string SECTION_DROPPED_FIELDS = '### 6.3';
    private const string SECTION_NEVER_WRITTEN = '## 7.';

    public function testEveryPersistedFieldOfACoveredEntityCarriesADecision(): void
    {
        foreach (array_keys(self::BACKED_UP) as $entityClass) {
            foreach ($this->persistedNames($entityClass) as $name) {
                self::assertTrue(
                    $this->isDeclared($entityClass, $name),
                    sprintf(
                        "%s::$%s is persisted but no backup decision exists for it.\n"
                        . 'Add it to BACKED_UP, NOT_BACKED_UP or NEVER_BACKED_UP in %s, '
                        . 'and add a row to docs/backup.md.',
                        $entityClass,
                        $name,
                        self::class,
                    ),
                );
            }
        }
    }

    /**
     * The per-field lists above only cover entities BACKED_UP names. A new
     * entity would slip past them entirely, so its scope is decided here.
     */
    public function testEveryMappedEntityCarriesAScopeDecision(): void
    {
        foreach ($this->mappedEntityClasses() as $entityClass) {
            self::assertTrue(
                $this->hasScopeDecision($entityClass),
                sprintf(
                    "%s is mapped but no backup scope decision exists for it.\n"
                    . 'Add it to BACKED_UP, INSTANCE_SCOPED or ACCOUNT_SCOPED_WHOLLY_DROPPED in %s.',
                    $entityClass,
                    self::class,
                ),
            );
        }
    }

    public function testEveryBackedUpFieldReachesTheExportersOutput(): void
    {
        $valuesByKind = $this->exportedValuesByKind('coverage@example.com');

        foreach (self::BACKED_UP as $entityClass => $fields) {
            $kind = self::KIND_OF[$entityClass];
            foreach ($fields as $field => $declared) {
                foreach ($this->exportedKeysFor($declared) as $exportedKey) {
                    $this->assertBackedUpFieldReachedTheExport(
                        $entityClass,
                        $field,
                        $exportedKey,
                        $kind,
                        $valuesByKind,
                    );
                }
            }
        }
    }

    /**
     * Checks the value, not just the key: a null would pass a key check, which is why FullyPopulatedAccount sets every
     * declared field. No field is excused; name a legitimate null here explicitly rather than weaken the assertion.
     *
     * @param array<string, array<string, list<mixed>>> $valuesByKind
     */
    private function assertBackedUpFieldReachedTheExport(
        string $entityClass,
        string $field,
        string $exportedKey,
        string $kind,
        array $valuesByKind,
    ): void {
        self::assertArrayHasKey(
            $exportedKey,
            $valuesByKind[$kind] ?? [],
            sprintf(
                '%s::$%s is declared BACKED_UP as "%s" on the %s line, but the exporter '
                . 'never writes that key.',
                $entityClass,
                $field,
                $exportedKey,
                $kind,
            ),
        );

        $values = $valuesByKind[$kind][$exportedKey];
        if (isset(self::NULL_ON_SOME_LINES[$kind][$exportedKey])) {
            self::assertNotEmpty(
                array_filter($values, static fn (mixed $value): bool => $value !== null),
                sprintf('%s::$%s is null on every %s line of a fully populated account.', $entityClass, $field, $kind),
            );

            return;
        }
        foreach ($values as $value) {
            self::assertNotNull(
                $value,
                sprintf(
                    '%s::$%s is declared BACKED_UP as "%s" on the %s line, but a fully '
                    . 'populated account still exports it as null. Populate the field in '
                    . 'FullyPopulatedAccount — that class exists to make this exact failure '
                    . 'impossible.',
                    $entityClass,
                    $field,
                    $exportedKey,
                    $kind,
                ),
            );
        }
    }

    /**
     * The other direction: every key on every line must be claimed by a declaration here, which is what notices an
     * ACCOUNT_SCOPED_WHOLLY_DROPPED entity starting to be exported.
     */
    public function testTheExportWritesNoKeyThatNoDeclarationClaims(): void
    {
        self::assertSame(
            [],
            $this->undeclaredExportedKeysByKind('dropped@example.com'),
            sprintf(
                "The exporter writes keys that no declaration in %s claims.\n"
                . 'If a wholly dropped entity has started reaching the file it is now partly '
                . 'backed up: move it to BACKED_UP and NOT_BACKED_UP, field by field. '
                . 'Otherwise declare the new key against the field it comes from.',
                self::class,
            ),
        );
    }

    /**
     * Keeps docs/backup.md's tables from falling behind the reason strings. Searched per section, because a backticked
     * name repeats across the page; two rows of one name inside one section still alias each other.
     */
    public function testEveryDroppedThingAppearsInTheUserFacingDoc(): void
    {
        $documentation = (string) file_get_contents(__DIR__ . '/../../../../../../docs/backup.md');

        $this->assertEveryEntityIsMentioned(self::INSTANCE_SCOPED, $documentation, self::SECTION_INSTANCE_SCOPED);
        $this->assertEveryEntityIsMentioned(
            self::ACCOUNT_SCOPED_WHOLLY_DROPPED,
            $documentation,
            self::SECTION_WHOLLY_DROPPED,
        );

        $this->assertEveryFieldHasARow(self::NOT_BACKED_UP, $documentation, self::SECTION_DROPPED_FIELDS);
        $this->assertEveryFieldHasARow(self::NEVER_BACKED_UP, $documentation, self::SECTION_NEVER_WRITTEN);
    }

    /**
     * @param array<class-string, string> $declarations
     */
    private function assertEveryEntityIsMentioned(
        array $declarations,
        string $documentation,
        string $sectionMarker,
    ): void {
        $section = $this->sectionOf($documentation, $sectionMarker);

        foreach (array_keys($declarations) as $entityClass) {
            $shortName = (new \ReflectionClass($entityClass))->getShortName();
            self::assertStringContainsString(
                $shortName,
                $section,
                sprintf(
                    'docs/backup.md section "%s" never mentions %s, which a backup drops.',
                    $sectionMarker,
                    $shortName,
                ),
            );
        }
    }

    /**
     * @param array<class-string, array<string, string>> $declarations
     */
    private function assertEveryFieldHasARow(array $declarations, string $documentation, string $sectionMarker): void
    {
        $section = $this->sectionOf($documentation, $sectionMarker);

        foreach ($declarations as $entityClass => $fields) {
            foreach (array_keys($fields) as $field) {
                self::assertStringContainsString(
                    '`' . $field . '`',
                    $section,
                    sprintf(
                        'docs/backup.md section "%s" has no row for %s::$%s, which a backup drops.',
                        $sectionMarker,
                        $entityClass,
                        $field,
                    ),
                );
            }
        }
    }

    /**
     * The lines under one heading, down to the next heading of the same or a
     * higher level. Empty is not a passing state: a renumbered page has to
     * fail here, rather than let every search run against nothing and pass.
     */
    private function sectionOf(string $documentation, string $marker): string
    {
        $level = \strlen(explode(' ', $marker, 2)[0]);
        $collected = [];
        $inside = false;

        foreach (explode("\n", $documentation) as $line) {
            if (!$inside) {
                $inside = str_starts_with($line, $marker);
                continue;
            }
            if ($this->startsANewSection($line, $level)) {
                break;
            }
            $collected[] = $line;
        }

        self::assertNotSame([], $collected, sprintf('docs/backup.md has no section "%s".', $marker));

        return implode("\n", $collected);
    }

    private function startsANewSection(string $line, int $level): bool
    {
        $hashes = strspn($line, '#');

        return 0 < $hashes && $hashes <= $level;
    }

    /**
     * @param string|list<string> $declared
     *
     * @return list<string>
     */
    private function exportedKeysFor(string|array $declared): array
    {
        return \is_string($declared) ? [$declared] : $declared;
    }

    /**
     * @param class-string $entityClass
     *
     * @return list<string> field names, embeddable parts and associations
     */
    private function persistedNames(string $entityClass): array
    {
        $metadata = $this->entityManager->getClassMetadata($entityClass);
        $names = array_merge($metadata->getFieldNames(), $metadata->getAssociationNames());

        return array_values(array_diff($names, self::UNIVERSALLY_SKIPPED));
    }

    private function isDeclared(string $entityClass, string $name): bool
    {
        foreach ([self::BACKED_UP, self::NOT_BACKED_UP, self::NEVER_BACKED_UP] as $declarations) {
            if (isset($declarations[$entityClass][$name])) {
                return true;
            }
        }

        return false;
    }

    private function hasScopeDecision(string $entityClass): bool
    {
        return isset(self::BACKED_UP[$entityClass])
            || isset(self::INSTANCE_SCOPED[$entityClass])
            || isset(self::ACCOUNT_SCOPED_WHOLLY_DROPPED[$entityClass]);
    }

    /** @return list<class-string> */
    private function mappedEntityClasses(): array
    {
        $classes = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isEmbeddedClass || $metadata->isMappedSuperclass) {
                continue;
            }
            $classes[] = $metadata->getName();
        }

        return $classes;
    }

    /**
     * Every exported key no declaration claims, by kind; empty passes. Per kind, since field names repeat across lines
     * and a global set would let any key excuse itself.
     *
     * @return array<string, list<string>>
     */
    private function undeclaredExportedKeysByKind(string $email): array
    {
        $undeclared = [];
        foreach ($this->exportedKeysByKind($email) as $kind => $keys) {
            $unclaimed = array_values(array_diff($keys, $this->claimedKeysOf($kind)));
            if ([] !== $unclaimed) {
                $undeclared[$kind] = $unclaimed;
            }
        }

        return $undeclared;
    }

    /** @return list<string> the keys one kind of line is allowed to carry */
    private function claimedKeysOf(string $kind): array
    {
        $declaredKeys = [];
        foreach (self::BACKED_UP as $entityClass => $fields) {
            if (self::KIND_OF[$entityClass] !== $kind) {
                continue;
            }
            foreach ($fields as $declared) {
                $declaredKeys[] = $this->exportedKeysFor($declared);
            }
        }

        return array_merge(
            self::EVERY_LINE,
            self::FILE_SCAFFOLDING[$kind] ?? [],
            $this->nestedValueObjectKeysOf($kind),
            ...$declaredKeys,
        );
    }

    /** @return list<string> */
    private function nestedValueObjectKeysOf(string $kind): array
    {
        $keys = [];
        foreach (self::NESTED_VALUE_OBJECTS[$kind] ?? [] as $listKey => $subkeys) {
            foreach ($subkeys as $subkey) {
                $keys[] = $listKey . '.' . $subkey;
            }
        }

        return $keys;
    }

    /**
     * The key half of exportedValuesByKind(), derived from it rather than walking the export twice.
     *
     * @return array<string, list<string>>
     */
    private function exportedKeysByKind(string $email): array
    {
        return array_map(array_keys(...), $this->exportedValuesByKind($email));
    }

    /**
     * Every value the exporter writes under each key, by kind, for one fully populated account: values, not only keys,
     * because a null would pass a key-only proof.
     *
     * @return array<string, array<string, list<mixed>>>
     */
    private function exportedValuesByKind(string $email): array
    {
        $user = $this->fullyPopulatedAccount()->create($email);

        $valuesByKind = [];
        foreach ($this->rawLinesOf($user) as $line) {
            $decoded = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $kind = $decoded['kind'] ?? '';
            self::assertIsString($kind);
            foreach ($this->valuesOfOneLine($decoded) as $key => $values) {
                $valuesByKind[$kind][$key] = array_merge($valuesByKind[$kind][$key] ?? [], $values);
            }
        }

        return $valuesByKind;
    }

    /**
     * Every NDJSON line the exporter writes for $user, across every gzip
     * part — the parts themselves are a download-time split, not a schema
     * distinction the coverage proof needs to keep separate.
     *
     * @return iterable<string>
     */
    private function rawLinesOf(User $user): iterable
    {
        foreach ($this->exporter()->parts($user, 'https://coverage.example') as $part) {
            foreach (explode("\n", (string) gzdecode($part->gzipBytes)) as $line) {
                if ('' !== $line) {
                    yield $line;
                }
            }
        }
    }

    /**
     * A line's values by key, plus a dotted key per nested key (`counts.feed`, `tags.position`), one level deep as the
     * format is. Each maps to a list, since a nested key repeats once per element.
     *
     * @param array<string, mixed> $line
     *
     * @return array<string, list<mixed>>
     */
    private function valuesOfOneLine(array $line): array
    {
        $values = [];
        foreach ($line as $key => $value) {
            $values[$key][] = $value;
            foreach ($this->nestedObjects($value) as $nested) {
                foreach ($nested as $nestedKey => $nestedValue) {
                    $values[$key . '.' . $nestedKey][] = $nestedValue;
                }
            }
        }

        return $values;
    }

    /**
     * The objects held under one key: the footer's `counts` is a single object, a subscription line's tag references
     * are a list of several.
     *
     * @return list<array<array-key, mixed>>
     */
    private function nestedObjects(mixed $value): array
    {
        if (!is_array($value) || [] === $value) {
            return [];
        }

        if (!array_is_list($value)) {
            return [$value];
        }

        $objects = [];
        foreach ($value as $element) {
            if (is_array($element)) {
                $objects[] = $element;
            }
        }

        return $objects;
    }

    private function fullyPopulatedAccount(): FullyPopulatedAccount
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        return new FullyPopulatedAccount($this->entityManager, $hasher);
    }

    private function exporter(): AccountBackupExporter
    {
        $exporter = self::getContainer()->get(AccountBackupExporter::class);
        self::assertInstanceOf(AccountBackupExporter::class, $exporter);

        return $exporter;
    }
}
