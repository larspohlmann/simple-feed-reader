<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Pass;

use App\Enum\FeedLanguage;
use App\Service\Curation\Trending\Model\EntryAnalysisModel;
use App\Service\Curation\Trending\Model\SharedArticleModel;
use App\Service\Curation\Trending\Model\WindowEntryModel;
use App\Service\Curation\Trending\Support\HeadlineBody;
use App\Service\Foundation\Stemming\WordEquivalents;

/** One pass's analyses: a word is stemmed once per language, the first spelling seen deciding its stems. */
final class HeadlineAnalyser
{
    /** @var array<string, list<string>> language value and word => its stem, then its parts' stems */
    private array $stemsByWord = [];

    public function __construct(
        private readonly WordEquivalents $equivalents,
        private readonly \DateTimeImmutable $analysedAt,
    ) {
    }

    public function analyse(WindowEntryModel $entry, ?SharedArticleModel $article): EntryAnalysisModel
    {
        return new EntryAnalysisModel(
            [
                $this->stemWords($entry->title, $entry->language),
                $this->stemWords($article->title ?? '', $article?->language),
                $this->stemWords(self::buildBody($entry), $entry->language),
                $this->stemWords($article->body ?? '', $article?->language),
            ],
            $article?->language,
            $this->analysedAt,
        );
    }

    /** @return list<array{string, list<string>}> */
    private function stemWords(string $text, ?FeedLanguage $language): array
    {
        $words = [];
        foreach ($this->equivalents->canonicalizeWords($text) as [$word, $bare]) {
            $words[$word] ??= [
                $word,
                $this->stemsByWord[$language?->value . ' ' . $word]
                    ??= $this->equivalents->stemWordAndParts($word, $bare, $language),
            ];
        }

        return array_values($words);
    }

    private static function buildBody(WindowEntryModel $entry): string
    {
        return $entry->titleDerived
            ? HeadlineBody::bodyAfterTitle($entry->title, $entry->summary, HeadlineBody::BODY_LENGTH)
            : HeadlineBody::body($entry->summary, HeadlineBody::BODY_LENGTH);
    }
}
