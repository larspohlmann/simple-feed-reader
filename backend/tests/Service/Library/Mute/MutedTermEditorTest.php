<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermLimitReachedException;
use App\Service\Library\Mute\Exception\MutedTermNotAHandleException;
use App\Service\Library\Mute\Exception\MutedTermTakenException;
use App\Service\Library\Mute\Factory\MutedTermFactory;
use App\Service\Library\Mute\Model\MutedReasonModel;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Mute\MutedTermEditor;
use App\Tests\DbTestCase;
use App\Tests\Support\ArrivedEntriesWiring;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\MockClock;

final class MutedTermEditorTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private MutedTermEditor $editor;
    private MutedEntryMatcher $matcher;
    private MutedEntryRepository $mutedEntries;
    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $clock = new MockClock('2026-11-29 12:00:00');
        $this->matcher = ArrivedEntriesWiring::buildMatcher($this->entityManager, $clock);
        $mutedTerms = $this->entityManager->getRepository(MutedTerm::class);
        $mutedEntries = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedTermRepository::class, $mutedTerms);
        self::assertInstanceOf(MutedEntryRepository::class, $mutedEntries);
        $this->mutedEntries = $mutedEntries;
        $this->editor = new MutedTermEditor(
            $mutedTerms,
            $mutedEntries,
            new MutedTermCandidateRepository($this->entityManager),
            new MutedTermFactory(new NaiveUtcClock($clock)),
            $this->matcher,
            $this->entityManager,
        );
        $this->user = $this->user('muter@example.com');
        $this->feed = new Feed('https://example.com/feed.xml');
        $this->entityManager->persist($this->feed);
        $this->entityManager->persist(new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-11-01')));
        $this->entityManager->flush();
    }

    public function testAddStoresTheNormalizedTermAndAWaitingBackfill(): void
    {
        $this->persistEntry($this->feed, 'Older');
        $newest = $this->persistEntry($this->feed, 'Newest');

        $term = $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, '  FC   Bayern '));

        self::assertNotNull($term->getId());
        self::assertSame('FC   Bayern', $term->getTerm());
        self::assertSame('fc bayern', $term->getNormalizedTerm());
        self::assertTrue($term->isBackfilling());
        self::assertSame($newest->requireId(), $term->getBackfillCeilingEntryId());
        self::assertSame(0, $term->getMatchedUpToEntryId());
    }

    public function testAddReadsTheCeilingOnceTheTermIsStored(): void
    {
        $this->persistEntry($this->feed, 'Newest');
        $recorder = $this->queryRecorder();

        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'Bayern'));

        $statements = $recorder->queries();
        $stored = array_key_first(array_filter($statements, static fn (string $sql): bool => str_starts_with(
            $sql,
            'INSERT INTO muted_term',
        )));
        $ceiling = array_key_first(array_filter($statements, static fn (string $sql): bool => str_contains(
            $sql,
            'MAX(e0_.id)',
        )));
        self::assertNotNull($stored);
        self::assertNotNull($ceiling);
        self::assertGreaterThan($stored, $ceiling);
    }

    public function testAddRefusesADuplicateWhateverItsCase(): void
    {
        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'Bayern'));

        $this->expectException(MutedTermTakenException::class);

        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'bayern'));
    }

    public function testARacingDuplicateThatReachesTheUniqueKeyIsTaken(): void
    {
        $connection = $this->entityManager->getConnection();
        $userId = $this->user->requireId();
        $this->entityManager->getEventManager()->addEventListener(
            Events::prePersist,
            new class ($connection, $userId) {
                public function __construct(
                    private readonly Connection $connection,
                    private readonly int $userId,
                ) {
                }

                public function prePersist(PrePersistEventArgs $event): void
                {
                    if (!$event->getObject() instanceof MutedTerm) {
                        return;
                    }
                    $this->connection->executeStatement(
                        'INSERT INTO muted_term (user_id, kind, term, normalized_term, created_at,'
                        . ' matched_up_to_entry_id, backfill_ceiling_entry_id)'
                        . " VALUES (:user, 'words', 'Racer', 'racer', '2026-11-29 12:00:00', 0, 0)",
                        ['user' => $this->userId],
                    );
                }
            },
        );

        $this->expectException(MutedTermTakenException::class);

        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'Racer'));
    }

    public function testTheSameTextIsNoDuplicateUnderTheOtherKind(): void
    {
        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'troll'));

        $term = $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Account, 'troll'));

        self::assertSame(MutedTermKind::Account, $term->getKind());
    }

    public function testAddRefusesTheHundredAndFirstTerm(): void
    {
        for ($index = 1; $index < MutedTermEditor::TERMS_PER_USER; $index++) {
            $this->persistMutedTerm($this->user, MutedTermKind::Words, 'term ' . $index);
        }
        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'the hundredth'));

        $this->expectException(MutedTermLimitReachedException::class);

        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, 'one too many'));
    }

    public function testAddRefusesAnAccountTermThatIsNoHandle(): void
    {
        $this->expectException(MutedTermNotAHandleException::class);

        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Account, 'did:plc:x'));
    }

    public function testAddRefusesABlankTerm(): void
    {
        $this->expectException(InvalidMutedTermException::class);

        $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, '   '));
    }

    public function testAddAcceptsATermAtTheLengthLimit(): void
    {
        $text = str_repeat('ü', MutedTerm::TERM_MAX_LENGTH);

        $term = $this->editor->add($this->user, new MutedTermDefinitionModel(MutedTermKind::Words, $text));

        self::assertSame($text, $term->getTerm());
    }

    public function testAddRefusesATermOverTheLengthLimit(): void
    {
        $this->expectException(InvalidMutedTermException::class);

        $this->editor->add(
            $this->user,
            new MutedTermDefinitionModel(MutedTermKind::Words, str_repeat('ü', MutedTerm::TERM_MAX_LENGTH + 1)),
        );
    }

    public function testRemovingOneOfTwoMatchingTermsKeepsTheEntryMutedByTheOther(): void
    {
        $first = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $this->persistMutedTerm($this->user, MutedTermKind::Words, 'tablet');
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->remove($first);

        $reasons = $this->mutedEntries->findReasonsForUser($this->user->requireId(), [$entry->requireId()]);
        self::assertSame(
            ['tablet'],
            array_map(static fn (MutedReasonModel $reason): string => $reason->term, array_values($reasons)),
        );
    }

    public function testRemovingTheLastTermReadsNoEntryToMatchAgain(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $this->matcher->matchArrived([$this->persistEntry($this->feed, '(g+) tablet')]);
        $recorder = $this->queryRecorder();

        $this->editor->remove($term);

        self::assertSame([], $recorder->queriesMatching('FROM entry '));
    }

    public function testRemovingTheOnlyTermUnmutes(): void
    {
        $term = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');
        $termId = $term->requireId();
        $entry = $this->persistEntry($this->feed, '(g+) tablet');
        $this->matcher->matchArrived([$entry]);

        $this->editor->remove($term);

        self::assertSame([], $this->mutedEntries->findReasonsForUser($this->user->requireId(), [$entry->requireId()]));
        self::assertNull($this->entityManager->getRepository(MutedTerm::class)->find($termId));
    }

    private function queryRecorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }
}
