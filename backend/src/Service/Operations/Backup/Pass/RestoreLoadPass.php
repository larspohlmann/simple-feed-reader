<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Pass;

use App\Entity\Feed;
use App\Entity\NetworkExclusion;
use App\Entity\Rule;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\InclusionSurface;
use App\Repository\RuleCandidateRepository;
use App\Service\Identity\Account\Model\AccountSettingsModel;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\LabelOrdering;
use App\Service\Library\Label\Model\LabelChangeModel;
use App\Service\Library\Rule\Factory\RuleFactory;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Library\Search\SavedSearchSlug;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\LabelLine;
use App\Service\Operations\Backup\Dto\BackupLine\SavedSearchLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Exception\BackupLoadFailedException;
use App\Service\Operations\Backup\Factory\RestoredFoundationFactory;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\RestoreResultModel;
use App\Service\Operations\Backup\Model\RuleLineModel;
use App\Service\Operations\Backup\RestoreFeeds\RestoreFeedsInterface;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The foundation's load (settings, tags, labels, saved searches, feeds, subscriptions, rules), built per restore for
 * its maps from names and URLs. It assumes a freshly reset account; entries and states belong to EntryPartRestorer.
 */
final class RestoreLoadPass
{
    /** @var array<string, Tag> */
    private array $tagsByName = [];

    /** @var array<string, Feed> */
    private array $feedsByUrl = [];

    /** @var list<FeedLine> held back until one lookup resolves them all */
    private array $heldFeedLines = [];

    /** @var array<string, Subscription> */
    private array $subscriptionsByFeedUrl = [];

    /** @var list<RuleLineModel> held back until the subscriptions and labels they name are stored */
    private array $heldRules = [];

    /** @var list<LabelLine> applied after the final flush, as ensureNamed() flushes on its own */
    private array $labelLines = [];

    /** @var list<SavedSearch> held back until the flush that assigns their id */
    private array $loadedSavedSearches = [];

    /** @var array{tags: int, savedSearches: int, feeds: int, subscriptions: int} */
    private array $counts = ['tags' => 0, 'savedSearches' => 0, 'feeds' => 0, 'subscriptions' => 0];

    private User $user;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RestoreFeedsInterface $feeds,
        private readonly SavedSearchSlug $slug,
        private readonly RestoredFoundationFactory $foundationFactory,
        private readonly AccountSettingsModel $accountSettings,
        private readonly LabelOrdering $labelOrdering,
        private readonly LabelEditor $labelEditor,
        private readonly RuleFactory $ruleFactory,
        private readonly RuleCandidateRepository $ruleCandidates,
    ) {
    }

    /**
     * @param \Generator<int, object> $lines
     */
    public function run(User $user, \Generator $lines): RestoreResultModel
    {
        $this->user = $user;
        foreach ($lines as $line) {
            $this->accept($line);
        }
        $this->resolveHeldFeeds();
        $this->flush();
        $this->regenerateSavedSearchSlugs();
        $this->orderLabels();
        $this->loadHeldRules();

        return RestoreResultModel::fromFoundationCounts(
            tags: $this->counts['tags'],
            savedSearches: $this->counts['savedSearches'],
            feeds: $this->counts['feeds'],
            subscriptions: $this->counts['subscriptions'],
        );
    }

    private function accept(object $line): void
    {
        match (true) {
            $line instanceof AccountLine => $this->loadAccount($line),
            $line instanceof TagLine => $this->loadTag($line),
            $line instanceof LabelLine => $this->holdLabel($line),
            $line instanceof SavedSearchLine => $this->loadSavedSearch($line),
            $line instanceof FeedLine => $this->holdFeed($line),
            $line instanceof SubscriptionLine => $this->loadSubscription($line),
            // The header carries provenance for the preview, nothing to load.
            default => null,
        };
    }

    private function loadAccount(AccountLine $line): void
    {
        $this->user->setLocale($line->locale);
        $this->accountSettings->reading->setScrapeFallbackEnabled($line->reading->scrapeFallbackEnabled);
        $this->accountSettings->reading->setMagazineStyle($line->reading->magazineStyle);
        $this->accountSettings->reading->setSidebarStyle($line->reading->sidebarStyle);
        $this->accountSettings->reading->setTheme($line->reading->theme);
        $this->accountSettings->reading->setHandedness($line->reading->handedness);
        $this->accountSettings->reading->setReadingWidth($line->reading->readingWidth);
        $this->accountSettings->sharing->setEnabled($line->sharingEnabled);
        $this->accountSettings->sharing->setHiddenTargets($line->hiddenShareTargets);
        $this->accountSettings->sharing->setRememberingShares($line->rememberShares);
        $this->accountSettings->reading->setTrendingEnabled($line->reading->trendingEnabled);
        $this->accountSettings->reading->setConfirmingMarkRead($line->reading->confirmMarkRead);
        $this->accountSettings->reading->setArticleLinkMenuEnabled($line->reading->articleLinkMenu);
        $this->accountSettings->feedDirectoryScope->change(
            $line->feedDirectoryScope->countries,
            $line->feedDirectoryScope->languages,
        );
        $this->loadNetworkSwitches($line->networks);
        $this->heldRules = $line->rules;
    }

    /**
     * Restored entries are matched as they settle, those already on the shared feeds by the backfill. It starts again
     * once the rules are stored: an entry a refresh stores in between would otherwise be matched by neither.
     */
    private function loadHeldRules(): void
    {
        $rules = $this->buildHeldRules();
        if ([] === $rules) {
            return;
        }

        foreach ($rules as $rule) {
            $this->entityManager->persist($rule);
        }
        $this->storeWithBackfill($rules);
        $this->storeWithBackfill($rules);
    }

    /** @param non-empty-array<string, Rule> $rules */
    private function storeWithBackfill(array $rules): void
    {
        $ceilingEntryId = $this->ruleCandidates->findNewestEntryId();
        foreach ($rules as $rule) {
            $rule->startBackfillUpTo($ceilingEntryId);
        }
        $this->flush();
    }

    /** @return array<string, Rule> two names in the file can mean one label, which leaves one rule of the two */
    private function buildHeldRules(): array
    {
        $rules = [];
        foreach ($this->heldRules as $line) {
            $rule = $this->buildRule($line);
            $key = implode(' ', [
                $rule->getAction()->value,
                $rule->getActionTargetId(),
                $rule->getKind()->value,
                $rule->getNormalizedTerm(),
            ]);
            $rules[$key] ??= $rule;
        }

        return $rules;
    }

    private function buildRule(RuleLineModel $line): Rule
    {
        $labelId = null === $line->labelName
            ? null
            : $this->labelEditor->ensureNamed($this->user, $line->labelName)->requireId();
        $rule = $this->ruleFactory->create(
            $this->user,
            new RuleDefinitionModel($line->condition, $line->action, $labelId),
        );
        if (null !== $line->feedUrls) {
            $rule->restrictToSubscriptions($this->findSubscriptions($line->feedUrls));
        }

        return $rule;
    }

    /**
     * @param list<string> $feedUrls
     *
     * @return list<Subscription> none for an address without a restored subscription
     */
    private function findSubscriptions(array $feedUrls): array
    {
        $userId = $this->user->requireId();
        $reboundUrls = array_map(
            static fn (string $feedUrl): string => SavedFeedUrl::rebound($feedUrl, $userId),
            $feedUrls,
        );

        return array_values(array_intersect_key($this->subscriptionsByFeedUrl, array_flip($reboundUrls)));
    }

    private function loadNetworkSwitches(AccountNetworkSwitchesModel $networks): void
    {
        foreach ($networks->savedSearchIncludedNetworks as $network) {
            $this->entityManager->persist(new SavedSearchNetworkInclusion($this->user, $network));
        }
        foreach (InclusionSurface::cases() as $surface) {
            foreach ($networks->excludedFrom($surface) as $network) {
                $this->entityManager->persist(new NetworkExclusion($this->user, $network, $surface));
            }
        }
    }

    private function loadTag(TagLine $line): void
    {
        $parent = $line->parent === null ? null : $this->tagNamed($line->parent);
        $tag = $this->foundationFactory->tag($this->user, $line, $parent);
        $this->entityManager->persist($tag);
        $this->tagsByName[$line->name] = $tag;
        ++$this->counts['tags'];
    }

    private function loadSavedSearch(SavedSearchLine $line): void
    {
        $savedSearch = new SavedSearch($this->user, $line->term, $line->wholeWord, $line->phrase);
        $savedSearch->setPosition($line->position);
        $this->entityManager->persist($savedSearch);
        $this->loadedSavedSearches[] = $savedSearch;
        ++$this->counts['savedSearches'];
    }

    /** The slug embeds the row's id, so it is built only after the flush; the file's own id is never restored. */
    private function regenerateSavedSearchSlugs(): void
    {
        if ([] === $this->loadedSavedSearches) {
            return;
        }

        foreach ($this->loadedSavedSearches as $savedSearch) {
            $this->slug->assignTo($savedSearch);
        }
        $this->flush();
    }

    /** Runs with no label line too: the labels the wipe kept then come back alphabetically. */
    private function orderLabels(): void
    {
        $lines = $this->labelLines;
        usort($lines, static fn (LabelLine $left, LabelLine $right): int => $left->position <=> $right->position);
        $changes = [];
        foreach ($lines as $line) {
            $changes[] = new LabelChangeModel($line->name, $line->style());
        }
        $this->labelOrdering->orderRestored($this->user, $changes);
    }

    private function holdLabel(LabelLine $line): void
    {
        $this->labelLines[] = $line;
    }

    private function holdFeed(FeedLine $line): void
    {
        $this->heldFeedLines[] = $line;
    }

    /**
     * BackupReader puts every feed line before the first subscription, so one query resolves the file's whole set.
     * A known feed row is shared: it is referenced, never updated, so a file's sourceFormat reaches only new rows.
     */
    private function resolveHeldFeeds(): void
    {
        $lines = $this->heldFeedLines;
        $this->heldFeedLines = [];
        if ([] === $lines) {
            return;
        }

        $urls = array_map(static fn (FeedLine $line): string => $line->url, $lines);
        $this->feedsByUrl += $this->feeds->findByUrlsIndexedByUrl($urls);
        foreach ($lines as $line) {
            $this->feedsByUrl[$line->url] ??= $this->createFeed($line);
        }
    }

    private function createFeed(FeedLine $line): Feed
    {
        $feed = $this->foundationFactory->feed($line);
        $this->entityManager->persist($feed);
        ++$this->counts['feeds'];

        return $feed;
    }

    private function loadSubscription(SubscriptionLine $line): void
    {
        $this->resolveHeldFeeds();
        $feed = $this->feedsByUrl[$line->feedUrl] ?? throw BackupLoadFailedException::danglingReference(sprintf(
            'Subscription to "%s" has no matching feed line.',
            $line->feedUrl,
        ));

        $subscription = $this->foundationFactory->subscription($this->user, $feed, $line);
        foreach ($line->tags as $tagReference) {
            $subscription->addTag($this->tagNamed($tagReference->name), $tagReference->position);
        }

        $this->entityManager->persist($subscription);
        $this->subscriptionsByFeedUrl[$line->feedUrl] = $subscription;
        ++$this->counts['subscriptions'];
    }

    /**
     * A backstop: BackupInspector already refused an undeclared tag in pass 1.
     * Reaching this means the wipe has run, so the user must learn the account is empty.
     */
    private function tagNamed(string $name): Tag
    {
        return $this->tagsByName[$name] ?? throw BackupLoadFailedException::danglingReference(sprintf(
            'The backup refers to tag "%s", which it never declares.',
            $name,
        ));
    }

    private function flush(): void
    {
        try {
            $this->entityManager->flush();
        } catch (DbalException $exception) {
            throw BackupLoadFailedException::from($exception);
        }
    }
}
