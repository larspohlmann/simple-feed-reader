<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Summary;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Enum\SummarySource;
use App\Service\Curation\Recommendation\Llm\Completion\Model\CompletionRequestModel;
use App\Service\Curation\Recommendation\Llm\Prompt\RecommendationAnswerBudget;
use App\Service\Curation\Summary\Factory\SummaryCompletionRequestFactory;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\Support\SummaryLength;
use App\Tests\Support\AiProviderSettingsFactory;
use PHPUnit\Framework\TestCase;

final class SummaryCompletionRequestFactoryTest extends TestCase
{
    public function testAsksForPlainTextInTheArticlesLanguage(): void
    {
        $request = $this->create(FeedLanguage::German, "Der  Text\n des Artikels.");

        self::assertNull($request->responseSchema);
        self::assertSame('qwen3-14b', $request->model);
        self::assertGreaterThanOrEqual(SummaryLength::MAX_ANSWER_TOKENS, $request->maxAnswerTokens);
        self::assertSame(['system', 'user'], array_column($request->messages, 'role'));
        self::assertStringContainsString('Write in German.', $request->messages[0]['content']);
        self::assertStringContainsString('60 to 80 words', $request->messages[0]['content']);
        self::assertSame("Title: Die Schlagzeile\n\nDer Text des Artikels.", $request->messages[1]['content']);
    }

    public function testAsksForTheWholeArticleWithItsMostImportantPointFirst(): void
    {
        $instructions = $this->create(null, 'Text.')->messages[0]['content'];

        self::assertStringContainsString('Its first sentence gives the most important point;', $instructions);
        self::assertStringContainsString(
            'the other sentences give what the middle and the end of the article add to it.',
            $instructions,
        );
        self::assertStringContainsString(
            'Where a later passage says more about something than an earlier one, follow the later passage.',
            $instructions,
        );
    }

    public function testAnUnknownLanguageFollowsTheArticle(): void
    {
        $request = $this->create(null, 'Text.');

        self::assertStringContainsString('in the language of the article', $request->messages[0]['content']);
        self::assertStringNotContainsString('German', $request->messages[0]['content']);
    }

    private function create(?FeedLanguage $language, string $sourceText): CompletionRequestModel
    {
        $connection = AiProviderSettingsFactory::buildOn('qwen3-14b');
        $now = new \DateTimeImmutable('2031-05-15 10:00:00');
        $entry = new Entry(new Feed('https://example.com/feed.rss'), 'guid', null, 'Die Schlagzeile', $now, $now);

        return (new SummaryCompletionRequestFactory(new RecommendationAnswerBudget()))->create(
            $connection,
            new SummaryRequestModel(
                new User('reader@example.test', $now),
                SummaryTarget::forEntry($entry, SummarySource::Reader),
                'Die Schlagzeile',
                $sourceText,
                $language,
            ),
        );
    }
}
