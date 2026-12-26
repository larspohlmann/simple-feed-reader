<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Category;
use App\Entity\Discussion;
use App\Entity\Entry;
use App\Entity\EntryAttachment;
use App\Entity\EntryAuthor;
use App\Entity\EntryCategory;
use App\Entity\EntryLabel;
use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\EntryTraits;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\ImageRendition;
use App\Entity\InclusionChange;
use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\NetworkExclusion;
use App\Entity\QuotedPostContent;
use App\Entity\QuotedPostReference;
use App\Entity\Rule;
use App\Entity\SavedEntryOrigin;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\CommentsLoad;
use App\Enum\EntryTrait;
use App\Enum\FeedLanguage;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\Theme;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Library\Rule\Support\RuleText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * One account with every backed-up field set to a non-null, non-default value: a field BackupSchemaCoverageTest reports
 * as new gets populated here. The feed URL derives from the email because feed.url is unique across the instance.
 */
final readonly class FullyPopulatedAccount
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function create(string $email): User
    {
        $user = (new UserFactory($this->entityManager, $this->hasher))->create($email, locale: 'de');
        $reading = StoredUserSettings::reading($this->entityManager, $user);
        $reading->setScrapeFallbackEnabled(true);
        $reading->setMagazineStyle(MagazineStyle::Airy);
        $reading->setSidebarStyle(SidebarStyle::Airy);
        $reading->setTheme(Theme::Classic);
        $reading->setHandedness(Handedness::Left);
        $reading->setReadingWidth(ReadingWidth::Full);
        $reading->setTrendingEnabled(false);
        $reading->setConfirmingMarkRead(false);
        $reading->setArticleLinkMenuEnabled(true);
        $reading->setHiddenTraits(EntryTraits::fromTraits(EntryTrait::YouTubeShort));
        $sharing = StoredUserSettings::sharing($this->entityManager, $user);
        $sharing->setEnabled(false);
        $sharing->setHiddenTargets(['facebook', 'x']);
        $sharing->setRememberingShares(false);
        StoredUserSettings::feedDirectoryScope($this->entityManager, $user)->change(['DE', 'AT'], ['de']);

        $parentTag = $this->parentTagFor($user);
        $this->entityManager->persist($parentTag);
        $tag = $this->tagFor($user, $parentTag);
        $this->entityManager->persist($tag);

        $this->entityManager->persist($this->savedSearchFor($user));
        $this->entityManager->persist(new SavedSearchNetworkInclusion($user, SocialNetwork::Mastodon));
        $this->entityManager->persist(
            new NetworkExclusion($user, SocialNetwork::Bluesky, InclusionSurface::ForYou),
        );
        $this->entityManager->persist(
            new NetworkExclusion($user, SocialNetwork::Mastodon, InclusionSurface::AllItems),
        );
        $this->entityManager->persist(
            new NetworkExclusion($user, SocialNetwork::Mastodon, InclusionSurface::Trending),
        );
        $this->entityManager->persist(
            new NetworkExclusion($user, SocialNetwork::Lemmy, InclusionSurface::YourStream),
        );
        $this->entityManager->persist($this->ruleFor($user, RuleConditionKind::Account, '@name@mastodon.example'));

        $feed = $this->feedFor($email);
        $this->entityManager->persist($feed);
        $subscription = $this->subscriptionFor($user, $feed, $tag);
        $this->entityManager->persist($subscription);
        $restrictedRule = $this->ruleFor($user, RuleConditionKind::Words, '(g+)');
        $restrictedRule->restrictToSubscriptions([$subscription]);
        $this->entityManager->persist($restrictedRule);

        $entry = $this->entryFor($feed);
        $this->entityManager->persist($entry);
        $this->entityManager->persist($this->stateFor($user, $entry));
        $work = new Label($user, 'Work');
        $work->restyle(new LabelStyle('#ff8800', 'work'));
        $this->entityManager->persist($work);
        $this->entityManager->persist(new EntryLabel($work, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager->persist(new EntryShare($user, $entry, new \DateTimeImmutable('2026-08-06T10:00:00Z')));
        $this->entityManager->persist(new LinkCard($entry, 0, SharedLinks::of($this->entityManager, new LinkCardContent(
            'https://shared.example/story',
            'The shared story',
            'What the shared page says about itself.',
            'https://shared.example/story.jpg',
            'Shared Example',
        ))));
        $category = new Category('populated-topic', 'https://populated.example/taxonomy');
        $this->entityManager->persist($category);
        $this->entityManager->persist(new EntryCategory($entry, $category, 0, 'Populated Topic'));
        $this->entityManager->persist(
            new SavedEntryOrigin($entry, new EntryOrigin('Populated origin', 'https://populated.example/favicon.ico')),
        );

        $this->entityManager->flush();
        $this->entityManager->persist($this->ruleFor($user, RuleConditionKind::Words, 'populated label', $work));
        $this->entityManager->flush();

        return $user;
    }

    private function ruleFor(User $user, RuleConditionKind $kind, string $term, ?Label $label = null): Rule
    {
        $normalized = RuleText::requireNormalized($kind, $term);

        return new Rule(
            $user,
            null === $label ? RuleAction::Mute : RuleAction::Label,
            $kind,
            $term,
            $normalized,
            new \DateTimeImmutable('2026-11-29 12:00:00'),
            $label,
        );
    }

    private function savedSearchFor(User $user): SavedSearch
    {
        $savedSearch = new SavedSearch($user, 'climate policy', true);
        $savedSearch->setPosition(3);

        return $savedSearch;
    }

    private function parentTagFor(User $user): Tag
    {
        $tag = new Tag($user, 'Reading');
        $tag->setColor('#112233');
        $tag->setIcon('menu_book');
        $tag->setPosition(1);

        return $tag;
    }

    private function tagFor(User $user, Tag $parent): Tag
    {
        $tag = new Tag($user, 'Long reads');
        $tag->setColor('#3355ff');
        $tag->setIcon('bookmark');
        $tag->setPosition(2);
        $tag->setParent($parent);
        $tag->changeInclusions(new InclusionChange(allItems: false));
        $tag->changeInclusions(new InclusionChange(forYou: false));
        $tag->changeInclusions(new InclusionChange(savedSearches: false));
        $tag->changeInclusions(new InclusionChange(trending: false));
        $tag->changeInclusions(new InclusionChange(yourStream: false));

        return $tag;
    }

    private function feedFor(string $email): Feed
    {
        $feed = new Feed('https://populated.example/' . rawurlencode($email) . '/feed.xml');
        $feed->setTitle('Populated');
        $feed->setSiteUrl('https://populated.example');
        $feed->setDescription('Every backed-up feed field, set.');
        $feed->setFaviconUrl('https://populated.example/favicon.ico');
        $feed->setImageUrl('https://populated.example/logo.png');
        $feed->setSourceFormat(SourceFormat::SCRAPED);
        $feed->recordTraits($feed->getTraits()->withLanguage(FeedLanguage::French));

        return $feed;
    }

    private function subscriptionFor(User $user, Feed $feed, Tag $tag): Subscription
    {
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable('2026-07-02T10:00:00Z'));
        $subscription->setCustomTitle('My populated feed');
        $subscription->setPosition(3);
        $subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-07-15T10:00:00Z'));
        $subscription->changeInclusions(new InclusionChange(allItems: false));
        $subscription->changeInclusions(new InclusionChange(forYou: false));
        $subscription->changeInclusions(new InclusionChange(savedSearches: false));
        $subscription->changeInclusions(new InclusionChange(trending: false));
        $subscription->changeInclusions(new InclusionChange(yourStream: false));
        $subscription->addTag($tag, 5);

        return $subscription;
    }

    private function entryFor(Feed $feed): Entry
    {
        $url = 'https://populated.example/article';
        $entry = new Entry(
            $feed,
            'populated-guid',
            $url,
            'An article with every field set',
            new \DateTimeImmutable('2026-08-02T10:00:00Z'),
            new \DateTimeImmutable('2026-08-03T10:00:00Z'),
            (new UrlNormalizer())->hash($url),
        );
        $entry->setAuthor(new EntryAuthor(
            'A. Author',
            'https://populated.example/authors/a',
            'https://populated.example/authors/a.jpg',
        ));
        $entry->recordText($entry->getText()->withSummary('A summary of the article.'));
        $entry->recordText($entry->getText()->withContentHtml('<p>The body of the article.</p>'));
        $entry->recordText($entry->getText()->withLanguage(FeedLanguage::English));
        $entry->getImage()->storePending('https://populated.example/lead.jpg', 1200, 630);
        $entry->getImage()->storeRenditions([
            new ImageRendition('https://populated.example/lead-600.jpg', 600),
            new ImageRendition('https://populated.example/lead.jpg', 1200),
        ]);
        $entry->setMedia(
            [
                new EntryMedium('https://populated.example/lead.jpg', 'image', 1200, 630),
                new EntryMedium(
                    'https://populated.example/clip.mp4',
                    'video',
                    null,
                    null,
                    'https://populated.example/poster.jpg',
                ),
            ],
            [new EntryAttachment('https://populated.example/episode.mp3', 'audio/mpeg', 3723, 4200000, 'Episode one')],
        );
        $entry->declareChapters([], 'https://populated.example/episode/chapters.json');
        $entry->setPublishedAt(new \DateTimeImmutable('2026-08-01T10:00:00Z'));
        $entry->setDiscussion(Discussion::withCommentsFeed(
            'https://populated.example/article#comments',
            'https://populated.example/article/comments.rss',
            CommentsLoad::Auto,
        ));
        $entry->setHeadline(Headline::derived('An article with every field set'));
        $entry->shareQuotedPost(new QuotedPostContent(
            'https://populated.example/@quoted/101',
            'Quoted Person',
            'quoted@populated.example',
            'https://populated.example/quoted.jpg',
            new \DateTimeImmutable('2026-08-01T09:00:00Z'),
            'The quoted words.',
            [new EntryMedium('https://populated.example/quoted-1.jpg', 'image', 800, 600)],
            new QuotedPostReference('https://populated.example/@deeper/100', 'deeper@populated.example'),
        ), SharedLinks::of($this->entityManager, new LinkCardContent(
            'https://populated.example/story',
            'A quoted story',
            'Its description.',
            'https://populated.example/story.jpg',
            'populated.example',
        )));

        return $entry;
    }

    private function stateFor(User $user, Entry $entry): EntryState
    {
        $state = new EntryState($user, $entry);
        StateMarks::markFavorite($state);
        StateMarks::markKept($state);
        $state->hide(new \DateTimeImmutable('2026-08-04T10:00:00Z'));
        $state->markViewed(new \DateTimeImmutable('2026-08-05T10:00:00Z'));
        StateMarks::markLiked($state, new \DateTimeImmutable('2026-08-06T10:00:00Z'));

        return $state;
    }
}
