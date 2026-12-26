<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Pass;

use App\Service\Outbound\Mail\Digest\Model\DealtSectionModel;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;

/** Deals the places of one mail to its sections in turn, so no article stands in it twice. */
final class DigestDealing
{
    /** More would take the HTML body past Gmail's clip at about 102 KB. */
    public const int PER_MAIL = 60;
    public const int PER_SECTION = 20;

    /** @var array<int, int> by article number, the position of the section that shows it */
    private array $takerByArticle = [];

    /** @var array<int, list<int>> by section position */
    private array $shownIds = [];

    /** @var array<int, int> by section position, the index of the next entry it has not looked at */
    private array $nextIndexes = [];

    /**
     * @param list<DigestSectionModel> $sections
     * @param array<int, int>          $articleByEntry by entry id; an entry that is gone is absent
     */
    public function __construct(private readonly array $sections, private readonly array $articleByEntry)
    {
    }

    /** @return list<DealtSectionModel> in the order of the sections, without those left with no article */
    public function deal(): array
    {
        $this->dealRounds();
        $dealt = [];
        foreach ($this->sections as $position => $section) {
            $totalCount = $this->countOwnArticles($position);
            if ($totalCount > 0) {
                $dealt[] = new DealtSectionModel($section, $this->shownIds[$position] ?? [], $totalCount);
            }
        }

        return $dealt;
    }

    private function dealRounds(): void
    {
        do {
            $takenBefore = \count($this->takerByArticle);
            foreach (array_keys($this->sections) as $position) {
                if ($this->hasPlaceFor($position)) {
                    $this->takeNextArticle($position);
                }
            }
        } while (\count($this->takerByArticle) > $takenBefore);
    }

    private function hasPlaceFor(int $position): bool
    {
        return \count($this->takerByArticle) < self::PER_MAIL
            && \count($this->shownIds[$position] ?? []) < self::PER_SECTION;
    }

    private function takeNextArticle(int $position): void
    {
        $entryIds = $this->sections[$position]->entryIds;
        for ($index = $this->nextIndexes[$position] ?? 0; $index < \count($entryIds); ++$index) {
            $article = $this->articleByEntry[$entryIds[$index]] ?? null;
            if ($article !== null && !isset($this->takerByArticle[$article])) {
                $this->takerByArticle[$article] = $position;
                $this->shownIds[$position][] = $entryIds[$index];
                break;
            }
        }
        $this->nextIndexes[$position] = $index + 1;
    }

    /** Counts the section's different articles that no other section shows. */
    private function countOwnArticles(int $position): int
    {
        $articles = [];
        foreach ($this->sections[$position]->entryIds as $entryId) {
            $article = $this->articleByEntry[$entryId] ?? null;
            if ($article !== null && ($this->takerByArticle[$article] ?? $position) === $position) {
                $articles[$article] = true;
            }
        }

        return \count($articles);
    }
}
