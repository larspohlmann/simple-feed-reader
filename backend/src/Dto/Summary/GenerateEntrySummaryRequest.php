<?php

declare(strict_types=1);

namespace App\Dto\Summary;

use App\Enum\SummarySource;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class GenerateEntrySummaryRequest
{
    public const int TEXT_MAX_LENGTH = 200000;

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: self::TEXT_MAX_LENGTH)]
        public string $text = '',
        #[Assert\Choice(callback: 'sources')]
        public string $source = '',
    ) {
    }

    /** @return list<string> */
    public static function sources(): array
    {
        return array_map(static fn (SummarySource $source): string => $source->value, SummarySource::cases());
    }

    public function toSource(): SummarySource
    {
        return SummarySource::from($this->source);
    }
}
