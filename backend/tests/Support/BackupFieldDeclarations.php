<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\EntryLabel;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\FeedDirectoryScope;
use App\Entity\Label;
use App\Entity\LinkCard;
use App\Entity\NetworkExclusion;
use App\Entity\ReadingSettings;
use App\Entity\Rule;
use App\Entity\SavedEntryOrigin;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\SharingSettings;
use App\Entity\Subscription;
use App\Entity\SubscriptionTag;
use App\Entity\Tag;
use App\Entity\User;
use App\Service\Operations\Backup\Support\BackupSchema;

/**
 * The backed-up fields, checked both ways from this one list: BackupSchemaCoverageTest proves the exporter writes each,
 * AccountRestorerTest that a Line DTO reads it back on restore.
 */
final class BackupFieldDeclarations
{
    /**
     * Doctrine class => [field or association => exported JSON key, or a list of keys when one field is written as
     * several]. BackupSchemaCoverageTest keeps the NOT_BACKED_UP and NEVER_BACKED_UP counterparts.
     */
    public const array BACKED_UP = [
        User::class => [
            'locale' => 'locale',
        ],
        SharingSettings::class => [
            'enabled' => 'sharingEnabled',
            'hiddenTargets' => 'hiddenShareTargets',
            'rememberingShares' => 'rememberShares',
        ],
        ReadingSettings::class => [
            'scrapeFallbackEnabled' => 'scrapeFallbackEnabled',
            'magazineStyle' => 'magazineStyle',
            'sidebarStyle' => 'sidebarStyle',
            'theme' => 'theme',
            'handedness' => 'handedness',
            'readingWidth' => 'readingWidth',
            'trendingEnabled' => 'trendingEnabled',
            'confirmingMarkRead' => 'confirmMarkRead',
            'articleLinkMenuEnabled' => 'articleLinkMenu',
            'hiddenTraits.bits' => 'hiddenTraits',
        ],
        FeedDirectoryScope::class => [
            'countries' => ['feedDirectoryScope', 'feedDirectoryScope.countries'],
            'languages' => 'feedDirectoryScope.languages',
        ],
        Tag::class => [
            'name' => 'name', 'color' => 'color', 'icon' => 'icon', 'position' => 'position', 'parent' => 'parent',
            'inclusions.allItems' => 'includeInAllItems', 'inclusions.forYou' => 'includeInForYou',
            'inclusions.savedSearches' => 'includeInSavedSearches', 'inclusions.trending' => 'includeInTrending',
            'inclusions.yourStream' => 'includeInYourStream',
        ],
        SavedSearch::class => [
            'term' => 'term', 'wholeWord' => 'wholeWord', 'phrase' => 'phrase', 'position' => 'position',
        ],
        SavedSearchNetworkInclusion::class => ['network' => 'savedSearchIncludedNetworks'],
        NetworkExclusion::class => [
            'network' => [
                'forYouExcludedNetworks', 'allItemsExcludedNetworks', 'trendingExcludedNetworks',
                'yourStreamExcludedNetworks',
            ],
            'surface' => [
                'forYouExcludedNetworks', 'allItemsExcludedNetworks', 'trendingExcludedNetworks',
                'yourStreamExcludedNetworks',
            ],
        ],
        Feed::class => [
            'url' => 'url', 'siteUrl' => 'siteUrl', 'title' => 'title',
            'description' => 'description', 'faviconUrl' => 'faviconUrl',
            'imageUrl' => 'imageUrl',
            'sourceFormat' => 'sourceFormat',
            'traits.language' => 'language',
        ],
        Subscription::class => [
            'feed' => 'feedUrl',
            'customTitle' => 'customTitle',
            'position' => 'position',
            'markedReadUntil' => 'markedReadUntil',
            'createdAt' => 'createdAt',
            'subscriptionTags' => 'tags',
            'inclusions.allItems' => 'includeInAllItems',
            'inclusions.forYou' => 'includeInForYou',
            'inclusions.savedSearches' => 'includeInSavedSearches',
            'inclusions.trending' => 'includeInTrending',
            'inclusions.yourStream' => 'includeInYourStream',
        ],
        SubscriptionTag::class => [
            'tag' => 'tags.name',
            'position' => 'tags.position',
        ],
        Entry::class => [
            'feed' => 'feedUrl',
            'guid.value' => 'guid', 'guid.hash' => 'guidHash', 'location.url' => 'url',
            'headline.title' => 'title', 'headline.derived' => 'titleDerived',
            'share.kind' => 'shareKind',
            // The quote rides in its entry's line as one object; its nested quote is one object inside it.
            'share.quotedPost.url' => ['quote', 'quote.url'],
            'share.quotedPost.authorName' => 'quote.authorName',
            'share.quotedPost.authorHandle' => 'quote.authorHandle',
            'share.quotedPost.authorAvatarUrl' => 'quote.authorAvatarUrl',
            'share.quotedPost.postedAt' => 'quote.postedAt',
            'share.quotedPost.text' => 'quote.text',
            'share.quotedPost.media' => 'quote.media',
            'share.quotedPost.nestedUrl' => 'quote.nestedQuote',
            'share.quotedPost.nestedHandle' => 'quote.nestedQuote',
            'quotedLink' => 'quote.linkCard',
            'author.name' => 'author', 'author.profileUrl' => 'authorUrl', 'author.avatarUrl' => 'authorAvatarUrl',
            'text.summary' => 'summary',
            'text.contentHtml' => 'contentHtml',
            'text.language' => 'language',
            'image.url' => 'imageUrl', 'image.width' => 'imageWidth',
            'image.height' => 'imageHeight', 'image.renditions' => 'imageRenditions',
            'mediaSet.media' => 'media', 'mediaSet.attachments' => 'attachments',
            'mediaSet.chapters.chapters' => 'chapters', 'mediaSet.chapters.url' => 'chaptersUrl',
            'dates.publishedAt' => 'publishedAt', 'dates.createdAt' => 'createdAt',
            'dates.effectiveDate' => 'effectiveDate',
            'discussion.url' => 'discussionUrl',
            'discussion.commentsFeedUrl' => 'commentsFeedUrl',
            'discussion.commentsLoad' => 'commentsLoad',
        ],
        LinkCard::class => [
            // A card rides in its entry's line, in post order, so neither the entry nor the position is a key.
            'entry' => 'linkCards', 'position' => 'linkCards',
            'link' => [
                'linkCards.url', 'linkCards.title', 'linkCards.description', 'linkCards.imageUrl',
                'linkCards.siteName',
            ],
        ],
        EntryCategory::class => [
            // A category rides in its entry's line, in declared order, so neither the entry nor the position is a key.
            'entry' => 'categories', 'position' => 'categories', 'label' => 'categories.label',
            'category' => ['categories.label', 'categories.scheme'],
        ],
        SavedEntryOrigin::class => [
            'entry' => 'origin', 'title' => 'origin.title', 'faviconUrl' => 'origin.faviconUrl',
        ],
        EntryState::class => [
            // Both halves: guidHash picks the entry within its feed, feedUrl the feed. Declaring only one would let
            // entryStateLine() drop the other unnoticed.
            'entry' => ['feedUrl', 'guidHash'],
            'isHidden' => 'isHidden', 'favoritedAt' => ['marks', 'marks.favoritedAt'], 'keptAt' => 'marks.keptAt',
            'hiddenAt' => 'hiddenAt', 'isViewed' => 'isViewed', 'viewedAt' => 'viewedAt',
            'likedAt' => 'marks.likedAt',
        ],
        EntryShare::class => [
            'entry' => ['feedUrl', 'guidHash'],
            'sharedAt' => 'sharedAt',
        ],
        Label::class => [
            'name' => 'name', 'position' => 'position', 'favoritesPosition' => 'favoritesPosition',
            'keptPosition' => 'keptPosition', 'color' => 'color', 'icon' => 'icon',
        ],
        EntryLabel::class => [
            'label' => ['datedLabels', 'datedLabels.name'], 'entry' => ['feedUrl', 'guidHash'],
            'labeledAt' => 'datedLabels.labeledAt',
        ],
        Rule::class => [
            'kind' => ['rules', 'rules.kind'], 'term' => 'rules.term',
            'allFeeds' => 'rules.feeds', 'subscriptions' => 'rules.feeds',
            'action' => 'rules.action', 'label' => 'rules.label',
        ],
    ];

    /** Doctrine class => the `kind` of the line its fields are written on. */
    public const array KIND_OF = [
        User::class => BackupSchema::KIND_ACCOUNT,
        ReadingSettings::class => BackupSchema::KIND_ACCOUNT,
        SharingSettings::class => BackupSchema::KIND_ACCOUNT,
        FeedDirectoryScope::class => BackupSchema::KIND_ACCOUNT,
        Tag::class => BackupSchema::KIND_TAG,
        SavedSearch::class => BackupSchema::KIND_SAVED_SEARCH,
        SavedSearchNetworkInclusion::class => BackupSchema::KIND_ACCOUNT,
        NetworkExclusion::class => BackupSchema::KIND_ACCOUNT,
        Feed::class => BackupSchema::KIND_FEED,
        Subscription::class => BackupSchema::KIND_SUBSCRIPTION,
        SubscriptionTag::class => BackupSchema::KIND_SUBSCRIPTION,
        Entry::class => BackupSchema::KIND_ENTRY,
        LinkCard::class => BackupSchema::KIND_ENTRY,
        EntryCategory::class => BackupSchema::KIND_ENTRY,
        SavedEntryOrigin::class => BackupSchema::KIND_ENTRY,
        EntryState::class => BackupSchema::KIND_ENTRY_STATE,
        EntryShare::class => BackupSchema::KIND_ENTRY_SHARE,
        Label::class => BackupSchema::KIND_LABEL,
        EntryLabel::class => BackupSchema::KIND_ENTRY_STATE,
        Rule::class => BackupSchema::KIND_ACCOUNT,
    ];

    private function __construct()
    {
        // Constants only; never instantiated.
    }
}
