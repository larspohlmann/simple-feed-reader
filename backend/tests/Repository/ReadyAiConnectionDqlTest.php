<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\AiProviderSettings;
use App\Entity\ModelDescriptor;
use App\Entity\SealedSecret;
use App\Enum\ScoringProtocol;
use App\Repository\ReadyAiConnectionDql;
use App\Service\Curation\Ai\Support\AiReadiness;
use App\Tests\DbTestCase;
use App\Tests\Support\AiProviderSettingsFactory;
use App\Tests\Support\SeedsUsers;
use Doctrine\ORM\QueryBuilder;

final class ReadyAiConnectionDqlTest extends DbTestCase
{
    use SeedsUsers;

    private const string CHOSEN_AT = '2026-12-14 09:00:00';

    public function testTheReadyConnectionQueryAgreesWithAiReadiness(): void
    {
        $connections = $this->seedEveryReadiness();

        self::assertSame(
            $this->idsWhere($connections, AiReadiness::isReady(...)),
            $this->idsFoundBy(ReadyAiConnectionDql::restrictToReady(...)),
        );
    }

    public function testTheReadyToWriteTextQueryAgreesWithAiReadiness(): void
    {
        $connections = $this->seedEveryReadiness();

        self::assertSame(
            $this->idsWhere($connections, AiReadiness::isReadyToWriteText(...)),
            $this->idsFoundBy(ReadyAiConnectionDql::restrictToReadyToWriteText(...)),
        );
    }

    public function testTheFixturesCoverBothAnswersOfBothQuestions(): void
    {
        $connections = $this->seedEveryReadiness();

        self::assertCount(2, $this->idsWhere($connections, AiReadiness::isReady(...)));
        self::assertCount(1, $this->idsWhere($connections, AiReadiness::isReadyToWriteText(...)));
    }

    /** @return list<AiProviderSettings> */
    private function seedEveryReadiness(): array
    {
        $owner = $this->user('ready-dql@example.test');
        $withoutModel = AiProviderSettingsFactory::build($owner);
        $llm = $this->withModel(AiProviderSettingsFactory::build($owner), null);
        $scoring = $this->withModel(AiProviderSettingsFactory::build($owner), ScoringProtocol::SystemOne);
        $replaced = $this->withModel(AiProviderSettingsFactory::build($owner), null);
        $replaced->replaceConnection(
            'https://other.example.test/v1',
            new SealedSecret('c', 'n', 's', 1),
            'cd34',
            new \DateTimeImmutable(self::CHOSEN_AT),
        );
        $connections = [$withoutModel, $llm, $scoring, $replaced];
        foreach ($connections as $connection) {
            $this->entityManager->persist($connection);
        }
        $this->entityManager->flush();

        return $connections;
    }

    private function withModel(AiProviderSettings $connection, ?ScoringProtocol $protocol): AiProviderSettings
    {
        $connection->chooseModel(
            new ModelDescriptor('model', 32768, $protocol),
            new \DateTimeImmutable(self::CHOSEN_AT),
        );

        return $connection;
    }

    /**
     * @param list<AiProviderSettings>          $connections
     * @param \Closure(AiProviderSettings): bool $question
     *
     * @return list<int>
     */
    private function idsWhere(array $connections, \Closure $question): array
    {
        $ids = [];
        foreach ($connections as $connection) {
            if ($question($connection)) {
                $ids[] = $connection->requireId();
            }
        }

        return $ids;
    }

    /**
     * @param \Closure(QueryBuilder, string): void $restriction
     *
     * @return list<int>
     */
    private function idsFoundBy(\Closure $restriction): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('connection')
            ->from(AiProviderSettings::class, 'connection')
            ->orderBy('connection.id', 'ASC');
        $restriction($qb, 'connection');

        $found = $qb->getQuery()->getResult();
        self::assertIsArray($found);

        $ids = [];
        foreach ($found as $connection) {
            self::assertInstanceOf(AiProviderSettings::class, $connection);
            $ids[] = $connection->requireId();
        }

        return $ids;
    }
}
