<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Label;
use App\Service\Library\Label\Model\LabelTalliesModel;
use App\Service\Library\Label\Model\LabelTallyModel;

final class LabelJson
{
    /** @return array{id: int, name: string, color: ?string, icon: ?string} */
    public static function one(Label $label): array
    {
        $style = $label->getStyle();

        return [
            'id' => $label->requireId(),
            'name' => $label->getName(),
            'color' => $style->color,
            'icon' => $style->icon,
        ];
    }

    /**
     * @param list<int> $entryIds the entries a label came off
     *
     * @return array{entryIds: list<int>}
     */
    public static function detached(array $entryIds): array
    {
        return ['entryIds' => $entryIds];
    }

    /**
     * @return array{
     *   labels: list<array{
     *     id: int, name: string, color: ?string, icon: ?string,
     *     favoriteCount: int, keptCount: int, articleCount: int, unreadCount: int, ruleCount: int,
     *     positions: array{labeled: int, favorites: int, kept: int}
     *   }>,
     *   unlabeled: array{favoriteCount: int, keptCount: int},
     *   labeledCount: int,
     *   unreadLabeledCount: int
     * }
     */
    public static function tallies(LabelTalliesModel $tallies): array
    {
        return [
            'labels' => array_map(
                static fn (LabelTallyModel $tally): array => [
                    'id' => $tally->id,
                    'name' => $tally->name,
                    'color' => $tally->style->color,
                    'icon' => $tally->style->icon,
                    'favoriteCount' => $tally->favoriteCount,
                    'keptCount' => $tally->keptCount,
                    'articleCount' => $tally->articleCount,
                    'unreadCount' => $tally->unreadCount,
                    'ruleCount' => $tally->ruleCount,
                    'positions' => [
                        'labeled' => $tally->positions->labeled,
                        'favorites' => $tally->positions->favorites,
                        'kept' => $tally->positions->kept,
                    ],
                ],
                $tallies->labels,
            ),
            'unlabeled' => [
                'favoriteCount' => $tallies->unlabeledFavoriteCount,
                'keptCount' => $tallies->unlabeledKeptCount,
            ],
            'labeledCount' => $tallies->labeledCount,
            'unreadLabeledCount' => $tallies->unreadLabeledCount,
        ];
    }
}
