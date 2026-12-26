<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\User;
use App\Enum\RecommendationEngineKind;

/** For a test case with an $entityManager. */
trait RecommendsEntries
{
    /** Stores a completed run that recommends the entries in this order. */
    private function recommend(User $user, Entry ...$entries): void
    {
        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-11-29 09:00:00'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-11-29 09:05:00'));
        $this->entityManager->persist($run);
        foreach (array_values($entries) as $index => $entry) {
            $this->entityManager->persist(new RecommendationItem($run, $entry, $index + 1, 'reason'));
        }
        $this->entityManager->flush();
    }
}
