<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Enum\FeedLanguage;

/**
 * One entry's headline analysis: each text's distinct canonical words in first-seen order, each with its stem and its
 * compound parts' stems.
 *
 * @phpstan-type AnalysedText list<array{string, list<string>}>
 */
final readonly class EntryAnalysisModel
{
    private const int TEXT_COUNT = 4;

    /**
     * @param array{AnalysedText, AnalysedText, AnalysedText, AnalysedText} $texts entry title, article title, entry
     *                                                                             body, article body
     */
    public function __construct(
        public array $texts,
        public ?FeedLanguage $articleLanguage,
        public \DateTimeImmutable $analysedAt,
    ) {
    }

    public static function fromStoredPayload(string $payload, \DateTimeImmutable $analysedAt): self
    {
        $decoded = self::requireObject($payload);
        $texts = $decoded['texts'] ?? null;
        if (!\is_array($texts) || !array_is_list($texts) || \count($texts) !== self::TEXT_COUNT) {
            throw new \UnexpectedValueException('A stored analysis holds four texts.');
        }

        return new self(
            [
                self::requireText($texts[0]),
                self::requireText($texts[1]),
                self::requireText($texts[2]),
                self::requireText($texts[3]),
            ],
            self::requireLanguage($decoded),
            $analysedAt,
        );
    }

    /** Lists of pairs, never maps keyed by word: a numeric word would come back as an int key. */
    public function toStoredPayload(): string
    {
        return json_encode(
            ['texts' => $this->texts, 'articleLanguage' => $this->articleLanguage?->value],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /** @return array<array-key, mixed> */
    private static function requireObject(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('A stored analysis is not JSON.', 0, $exception);
        }
        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new \UnexpectedValueException('A stored analysis is a JSON object.');
        }

        return $decoded;
    }

    /** @param array<array-key, mixed> $decoded */
    private static function requireLanguage(array $decoded): ?FeedLanguage
    {
        if (!\array_key_exists('articleLanguage', $decoded)) {
            throw new \UnexpectedValueException('A stored analysis names its article language.');
        }
        $language = $decoded['articleLanguage'];
        if ($language === null) {
            return null;
        }
        if (!\is_string($language)) {
            throw new \UnexpectedValueException('A stored analysis names its article language as a string.');
        }

        return FeedLanguage::tryFrom($language)
            ?? throw new \UnexpectedValueException('A stored analysis names an unknown article language.');
    }

    /** @return AnalysedText */
    private static function requireText(mixed $text): array
    {
        if (!\is_array($text) || !array_is_list($text)) {
            throw new \UnexpectedValueException('A stored text is a list of words.');
        }

        return array_map(self::requireWord(...), $text);
    }

    /** @return array{string, list<string>} */
    private static function requireWord(mixed $word): array
    {
        if (!\is_array($word) || !array_is_list($word) || \count($word) !== 2 || !\is_string($word[0])) {
            throw new \UnexpectedValueException('A stored word is a pair of the word and its stems.');
        }

        return [$word[0], self::requireStems($word[1])];
    }

    /** @return list<string> */
    private static function requireStems(mixed $stems): array
    {
        if (!\is_array($stems) || $stems === [] || !array_is_list($stems)) {
            throw new \UnexpectedValueException('A stored word has a list of stems.');
        }

        return array_map(
            static fn (mixed $stem): string => \is_string($stem)
                ? $stem
                : throw new \UnexpectedValueException('A stored stem is a string.'),
            $stems,
        );
    }
}
