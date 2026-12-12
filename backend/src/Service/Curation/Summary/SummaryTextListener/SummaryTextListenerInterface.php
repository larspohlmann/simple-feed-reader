<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\SummaryTextListener;

/** Who watches a summary being written: told the whole text so far each time it grows. */
interface SummaryTextListenerInterface
{
    public function textGrew(string $textSoFar): void;
}
