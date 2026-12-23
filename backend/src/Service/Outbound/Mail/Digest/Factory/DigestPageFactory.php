<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Factory;

use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPageGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPageModel;

/**
 * Projects a DigestModel to the capped page an HTML mail renders: the card budget
 * is dealt out across the groups so the body stays under Gmail's ~102 KB clip.
 */
final readonly class DigestPageFactory
{
    public const int DEFAULT_MAX_CARDS = 30;

    public function build(DigestModel $model, int $maxCards): DigestPageModel
    {
        $shares = $this->dealCardsInTurn($model->groups, $maxCards);
        $groups = [];

        foreach ($model->groups as $index => $group) {
            $cards = \array_slice($group->entries, 0, $shares[$index]);

            $groups[] = new DigestPageGroupModel(
                $group->title,
                $group->totalCount,
                $cards,
                $group->totalCount - \count($cards),
                $group->moreUrl,
            );
        }

        return new DigestPageModel($groups, $model->totalCount, $model->openReaderUrl);
    }

    /**
     * @param list<DigestGroupModel> $groups
     *
     * @return array<int, int> cards per group, keyed like $groups
     */
    private function dealCardsInTurn(array $groups, int $maxCards): array
    {
        $shares = array_map(static fn (): int => 0, $groups);
        $budget = $maxCards;

        do {
            $hasDealt = false;

            foreach ($groups as $index => $group) {
                if ($budget > 0 && $shares[$index] < \count($group->entries)) {
                    ++$shares[$index];
                    --$budget;
                    $hasDealt = true;
                }
            }
        } while ($hasDealt);

        return $shares;
    }
}
