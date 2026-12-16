<?php

declare(strict_types=1);

namespace App\Service\Content\Chapter\Model;

use App\Entity\EntryChapter;
use App\Entity\EntryMedia;

final readonly class EmbedDetailsModel
{
    private const array CACHE_KEYS = [
        'title',
        'durationSeconds',
        'chapters',
        'artworkUrl',
        'description',
        'channel',
        'publishedAt',
    ];

    /** @param list<EntryChapter> $chapters */
    public function __construct(
        public ?string $title,
        public ?int $durationSeconds,
        public array $chapters,
        public ?string $artworkUrl,
        public string $description = '',
        public ?string $channel = null,
        public ?\DateTimeImmutable $publishedAt = null,
    ) {
    }

    /**
     * @return array{title: string|null, durationSeconds: int|null,
     *   chapters: list<array{startSeconds: int, title: string}>, artworkUrl: string|null,
     *   description: string, channel: string|null, publishedAt: int|null}
     */
    public function toCacheEntry(): array
    {
        return [
            'title' => $this->title,
            'durationSeconds' => $this->durationSeconds,
            'chapters' => EntryMedia::toJsonList($this->chapters),
            'artworkUrl' => $this->artworkUrl,
            'description' => $this->description,
            'channel' => $this->channel,
            'publishedAt' => $this->publishedAt?->getTimestamp(),
        ];
    }

    public static function fromCacheEntryOrNull(mixed $stored): ?self
    {
        if (!\is_array($stored) || !self::hasEveryKey($stored) || !self::holdsValidValues($stored)) {
            return null;
        }
        $chapters = self::chaptersFrom($stored['chapters']);
        if ($chapters === null) {
            return null;
        }

        return new self(
            $stored['title'],
            $stored['durationSeconds'],
            $chapters,
            $stored['artworkUrl'],
            $stored['description'],
            $stored['channel'],
            $stored['publishedAt'] === null ? null : new \DateTimeImmutable('@' . $stored['publishedAt']),
        );
    }

    /** @param array<mixed> $stored */
    private static function hasEveryKey(array $stored): bool
    {
        return array_diff(self::CACHE_KEYS, array_keys($stored)) === [];
    }

    /**
     * @param array<mixed> $stored
     *
     * @phpstan-assert-if-true array{title: string|null, durationSeconds: int|null, chapters: mixed,
     *   artworkUrl: string|null, description: string, channel: string|null, publishedAt: int|null} $stored
     */
    private static function holdsValidValues(array $stored): bool
    {
        return self::isOptionalText($stored['title'])
            && self::isDuration($stored['durationSeconds'])
            && self::isOptionalText($stored['artworkUrl'])
            && \is_string($stored['description'])
            && self::isOptionalText($stored['channel'])
            && ($stored['publishedAt'] === null || \is_int($stored['publishedAt']));
    }

    /** @phpstan-assert-if-true string|null $text */
    private static function isOptionalText(mixed $text): bool
    {
        return $text === null || \is_string($text);
    }

    /** @phpstan-assert-if-true int|null $durationSeconds */
    private static function isDuration(mixed $durationSeconds): bool
    {
        return $durationSeconds === null || (\is_int($durationSeconds) && $durationSeconds > 0);
    }

    /** @return list<EntryChapter>|null */
    private static function chaptersFrom(mixed $stored): ?array
    {
        if (!\is_array($stored) || !array_is_list($stored)) {
            return null;
        }
        $chapters = [];
        foreach ($stored as $chapter) {
            if (!\is_array($chapter) || array_is_list($chapter)) {
                return null;
            }
            /** @var array<string, mixed> $chapter */
            if (!EntryChapter::isComplete($chapter)) {
                return null;
            }
            $chapters[] = EntryChapter::fromStored($chapter);
        }

        return $chapters;
    }
}
