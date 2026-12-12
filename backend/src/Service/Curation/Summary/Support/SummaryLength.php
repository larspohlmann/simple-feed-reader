<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Support;

final class SummaryLength
{
    public const int MIN_SOURCE_WORDS = 200;

    public const int MAX_SOURCE_CHARS = 20_000;

    public const int MAX_ANSWER_TOKENS = 400;

    private function __construct()
    {
    }
}
