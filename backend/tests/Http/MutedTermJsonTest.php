<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Http\MutedTermJson;
use PHPUnit\Framework\TestCase;

final class MutedTermJsonTest extends TestCase
{
    public function testOneShapesTheTermWithItsCountAndBackfillState(): void
    {
        $term = $this->term(MutedTermKind::Words, 'Bayern');
        $this->giveId($term, 11);
        $term->startBackfillUpTo(5);

        self::assertSame(
            ['id' => 11, 'kind' => 'words', 'term' => 'Bayern', 'mutedCount' => 7, 'backfilling' => true],
            MutedTermJson::one($term, 7),
        );
    }

    public function testAMatchedTermIsNoLongerBackfilling(): void
    {
        $term = $this->term(MutedTermKind::Account, 'jane@mastodon.social');
        $this->giveId($term, 12);
        $term->startBackfillUpTo(5);
        $term->advanceMatchedUpTo(5);

        $shaped = MutedTermJson::one($term, 0);

        self::assertSame('account', $shaped['kind']);
        self::assertFalse($shaped['backfilling']);
    }

    public function testListKeepsTheOrderAndTakesEachCountByTermId(): void
    {
        $first = $this->term(MutedTermKind::Words, 'one');
        $second = $this->term(MutedTermKind::Words, 'two');
        $this->giveId($first, 3);
        $this->giveId($second, 4);

        $shaped = MutedTermJson::list([$first, $second], [4 => 9]);

        self::assertSame(
            [
                ['id' => 3, 'kind' => 'words', 'term' => 'one', 'mutedCount' => 0, 'backfilling' => false],
                ['id' => 4, 'kind' => 'words', 'term' => 'two', 'mutedCount' => 9, 'backfilling' => false],
            ],
            $shaped['terms'],
        );
    }

    private function term(MutedTermKind $kind, string $text): MutedTerm
    {
        return new MutedTerm(
            new User('json@example.com', new \DateTimeImmutable('2026-11-29')),
            $kind,
            $text,
            strtolower($text),
            new \DateTimeImmutable('2026-11-29'),
        );
    }

    private function giveId(MutedTerm $term, int $id): void
    {
        new \ReflectionProperty(MutedTerm::class, 'id')->setValue($term, $id);
    }
}
