<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Pass;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\InclusionSwitches;
use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\LabelRepository;
use App\Repository\RuleCandidateRepository;
use App\Service\Ingestion\Feed\Factory\FeedFactory;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\LabelOrdering;
use App\Service\Library\Rule\Factory\RuleFactory;
use App\Service\Library\Search\SavedSearchSlug;
use App\Service\Library\Tag\Factory\TagFactory;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Operations\Backup\Dto\BackupLine\LabelLine;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Service\Operations\Backup\Exception\BackupLoadFailedException;
use App\Service\Operations\Backup\Factory\RestoredFoundationFactory;
use App\Service\Operations\Backup\Pass\RestoreLoadPass;
use App\Service\Operations\Backup\RestoreFeeds\RestoreFeedsInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\SerializesBackupLines;
use App\Tests\Support\UnsavedUserSettings;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Pins the one-query feed lookup, and the flush wrap no file content can reach: pass 1 refuses duplicates, so only a
 * driver failure is left, which a fake EntityManager whose flush() throws stands in for. The label order runs on the
 * real database, so a run that reaches it needs a saved user.
 */
final class RestoreLoadPassTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;
    use SerializesBackupLines;

    public function testTheFeedLookupRunsOnceForTheWholeFileAndCreatesWhatItMisses(): void
    {
        $user = $this->user('one-lookup@example.com');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $feeds = $this->createMock(RestoreFeedsInterface::class);
        $feeds->expects($this->once())
            ->method('findByUrlsIndexedByUrl')
            ->with(['https://known.example/feed.xml', 'https://new.example/feed.xml'])
            ->willReturn(['https://known.example/feed.xml' => new Feed('https://known.example/feed.xml')]);
        $pass = new RestoreLoadPass(
            $entityManager,
            $feeds,
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of($user),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        $result = $pass->run($user, (function () {
            yield $this->feedLine('https://known.example/feed.xml');
            yield $this->feedLine('https://new.example/feed.xml');
            yield $this->subscriptionLine('https://known.example/feed.xml');
            yield $this->subscriptionLine('https://new.example/feed.xml');
        })());

        self::assertSame(1, $result->feeds);
        self::assertSame(2, $result->subscriptions);
    }

    public function testFeedsWithNoSubscriptionAreStillResolvedAtTheFinalFlush(): void
    {
        $user = $this->user('feeds-only@example.com');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $feeds = $this->createMock(RestoreFeedsInterface::class);
        $feeds->expects($this->once())
            ->method('findByUrlsIndexedByUrl')
            ->with(['https://orphan-one.example/feed.xml', 'https://orphan-two.example/feed.xml'])
            ->willReturn([]);
        $pass = new RestoreLoadPass(
            $entityManager,
            $feeds,
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of($user),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        // No subscription line ever runs, so loadSubscription() never gets a
        // chance to call resolveHeldFeeds() itself — only the final flush can
        // still resolve (and create) these feeds.
        $result = $pass->run($user, (function () {
            yield $this->feedLine('https://orphan-one.example/feed.xml');
            yield $this->feedLine('https://orphan-two.example/feed.xml');
        })());

        self::assertSame(2, $result->feeds);
        self::assertSame(0, $result->subscriptions);
    }

    public function testLabelLinesAreOrderedByTheirPositionNotByTheirPlaceInTheFile(): void
    {
        $user = $this->user('label-positions@example.com');
        $pass = new RestoreLoadPass(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(RestoreFeedsInterface::class),
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of($user),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        $pass->run($user, (function () {
            yield new LabelLine('Archiv', 1, null, null);
            yield new LabelLine('Zeitung', 0, null, null);
        })());

        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);
        $this->entityManager->clear();
        self::assertSame(
            ['Zeitung', 'Archiv', 'Read later'],
            array_map(static fn (Label $label): string => $label->getName(), $labels->findForUser($user->requireId())),
        );
    }

    public function testARestoredLabelGetsTheColourAndIconTheFileCarries(): void
    {
        $user = $this->user('label-style-restore@example.com');
        $pass = new RestoreLoadPass(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(RestoreFeedsInterface::class),
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of($user),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        $pass->run($user, (function () {
            yield new LabelLine('Rezepte', 0, '#ff8800', 'restaurant');
            yield new LabelLine('Plain', 1, null, null);
        })());

        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);
        $this->entityManager->clear();
        $styled = $labels->findForUserByName($user->requireId(), 'Rezepte');
        $plain = $labels->findForUserByName($user->requireId(), 'Plain');
        self::assertEquals(new LabelStyle('#ff8800', 'restaurant'), $styled?->getStyle());
        self::assertEquals(new LabelStyle(), $plain?->getStyle());
    }

    public function testALabelListedTwiceTakesItsStyleFromTheFirstLine(): void
    {
        $user = $this->user('label-style-twice@example.com');
        $pass = new RestoreLoadPass(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(RestoreFeedsInterface::class),
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of($user),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        $pass->run($user, (function () {
            yield new LabelLine('Rezepte', 0, '#ff8800', 'restaurant');
            yield new LabelLine('rezepte', 1, '#0000ff', 'star');
        })());

        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);
        $this->entityManager->clear();
        $restored = $labels->findForUserByName($user->requireId(), 'Rezepte');
        self::assertEquals(new LabelStyle('#ff8800', 'restaurant'), $restored?->getStyle());
    }

    private function feedLine(string $url): FeedLine
    {
        return new FeedLine(
            url: $url,
            siteUrl: null,
            title: null,
            description: null,
            faviconUrl: null,
            imageUrl: null,
            sourceFormat: 'xml',
        );
    }

    private function subscriptionLine(string $feedUrl): SubscriptionLine
    {
        return new SubscriptionLine(
            feedUrl: $feedUrl,
            customTitle: null,
            position: 0,
            markedReadUntil: null,
            createdAt: new \DateTimeImmutable('2026-07-01 08:00:00'),
            tags: [],
            inclusions: new InclusionSwitches(),
        );
    }

    public function testTheRulesAreStoredWithTheirFeedsOnceTheSubscriptionsAre(): void
    {
        $user = $this->user('rules-last@example.com');
        $persisted = [];
        $storedPerFlush = [];
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback(
            static function () use (&$persisted, &$storedPerFlush): void {
                $storedPerFlush[] = $persisted;
                $persisted = [];
            },
        );

        $this->passOver($user, $entityManager)->run($user, (function () {
            yield self::accountLine([
                ['kind' => 'words', 'term' => 'chosen', 'feeds' => ['https://chosen.example/feed.xml'],
                    'action' => 'mute'],
                ['kind' => 'words', 'term' => 'none left', 'feeds' => [], 'action' => 'mute'],
                ['kind' => 'words', 'term' => 'everywhere', 'action' => 'label', 'label' => 'Work'],
            ]);
            yield $this->feedLine('https://chosen.example/feed.xml');
            yield $this->feedLine('https://other.example/feed.xml');
            yield $this->subscriptionLine('https://chosen.example/feed.xml');
            yield $this->subscriptionLine('https://other.example/feed.xml');
        })());

        self::assertCount(2, array_filter(
            $storedPerFlush[0],
            static fn (object $entity): bool => $entity instanceof Subscription,
        ));
        self::assertSame(
            ['chosen' => ['https://chosen.example/feed.xml'], 'none left' => [], 'everywhere' => null],
            self::findFeedUrlsByTerm($storedPerFlush[1]),
        );
    }

    public function testAPostStoredWithTheRulesIsStillLeftToTheBackfill(): void
    {
        $user = $this->user('late-post@example.com');
        $feed = $this->persistFeed();
        $rules = [];
        $latePost = null;
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use (&$rules): void {
            if ($entity instanceof Rule) {
                $rules[] = $entity;
            }
        });
        $entityManager->method('flush')->willReturnCallback(function () use (&$rules, &$latePost, $feed): void {
            if ([] !== $rules) {
                $latePost ??= $this->persistEntry($feed, 'Stored by a refresh');
            }
        });

        $this->passOver($user, $entityManager)->run($user, (function () {
            yield self::accountLine([['kind' => 'words', 'term' => '(g+)', 'action' => 'mute']]);
        })());

        self::assertCount(1, $rules);
        self::assertInstanceOf(Entry::class, $latePost);
        self::assertSame($latePost->requireId(), $rules[0]->getBackfillCeilingEntryId());
    }

    /** @param list<array<string, mixed>> $rules */
    private static function accountLine(array $rules): AccountLine
    {
        return self::lines()->requireLine(AccountLine::class, [
            'kind' => 'account',
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'rules' => $rules,
        ]);
    }

    /**
     * @param list<object> $entities
     *
     * @return array<string, list<string>|null> null for a rule on all feeds
     */
    private static function findFeedUrlsByTerm(array $entities): array
    {
        $feedUrls = [];
        foreach ($entities as $entity) {
            if ($entity instanceof Rule) {
                $feedUrls[$entity->getTerm()] = $entity->isForAllFeeds() ? null : array_map(
                    static fn (Subscription $chosen): string => $chosen->getFeed()->getUrl(),
                    $entity->getSubscriptions(),
                );
            }
        }

        return $feedUrls;
    }

    private function passOver(User $user, EntityManagerInterface $entityManager): RestoreLoadPass
    {
        return new RestoreLoadPass(
            $entityManager,
            $this->createStub(RestoreFeedsInterface::class),
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of($user),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );
    }

    public function testADatabaseFailureDuringTheAccountShapeFlushIsAWrappedBackupError(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException($this->dbalException());
        $pass = new RestoreLoadPass(
            $entityManager,
            $this->createStub(RestoreFeedsInterface::class),
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of(new User('settings@example.com', new \DateTimeImmutable('2026-08-01'))),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        $this->expectException(BackupLoadFailedException::class);
        $pass->run(new User('flush-fails@example.com', new \DateTimeImmutable('2026-08-01')), (function () {
            yield from [];
        })());
    }

    public function testAParentTagTheFileNeverDeclaresIsADanglingReference(): void
    {
        $pass = new RestoreLoadPass(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(RestoreFeedsInterface::class),
            $this->savedSearchSlug(),
            self::rows(),
            UnsavedUserSettings::of(new User('settings@example.com', new \DateTimeImmutable('2026-08-01'))),
            $this->labelOrdering(),
            $this->labelEditor(),
            $this->ruleFactory(),
            new RuleCandidateRepository($this->entityManager),
        );

        try {
            $pass->run(new User('dangling-parent@example.com', new \DateTimeImmutable('2026-08-01')), (function () {
                yield new TagLine('Long reads', null, null, 0, 'Reading');
            })());
            self::fail('The restore accepted a parent tag the file never declares.');
        } catch (BackupLoadFailedException $exception) {
            self::assertSame(
                'The backup refers to tag "Reading", which it never declares.',
                $exception->getPrevious()?->getMessage(),
            );
        }
    }

    private function labelOrdering(): LabelOrdering
    {
        $ordering = self::getContainer()->get(LabelOrdering::class);
        self::assertInstanceOf(LabelOrdering::class, $ordering);

        return $ordering;
    }

    private function labelEditor(): LabelEditor
    {
        $editor = self::getContainer()->get(LabelEditor::class);
        self::assertInstanceOf(LabelEditor::class, $editor);

        return $editor;
    }

    private function ruleFactory(): RuleFactory
    {
        $factory = self::getContainer()->get(RuleFactory::class);
        self::assertInstanceOf(RuleFactory::class, $factory);

        return $factory;
    }

    private function dbalException(): DbalException
    {
        return new class ('the database rejected a value') extends \Exception implements DbalException {
        };
    }

    /**
     * `final readonly` rules out a mock double, and none of these tests
     * carry a saved-search line anyway — the collaborator never runs, so a
     * real instance merely satisfies the constructor.
     */
    private function savedSearchSlug(): SavedSearchSlug
    {
        return new SavedSearchSlug(new AsciiSlugger());
    }

    private static function rows(): RestoredFoundationFactory
    {
        return new RestoredFoundationFactory(new TagFactory(), new FeedFactory());
    }
}
