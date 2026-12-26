<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Index\Model;

use App\Pagination\EntryCursor;

/**
 * What one search read answers with: the matching entry ids, in the engine's
 * own order, and the words it actually matched — which can differ from the
 * words the user typed once typo tolerance is in play.
 */
final readonly class IndexMatchesModel
{
    /**
     * @param list<int>        $entryIds     in the order asked for, exactly as the engine returned them
     * @param list<string>     $matchedWords deduplicated, case as the engine highlighted it
     * @param EntryCursor|null $lastHit      where the next page of this search starts
     */
    public function __construct(
        public array $entryIds,
        public array $matchedWords,
        public ?EntryCursor $lastHit = null,
    ) {
    }
}
