<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Factory;

use App\Entity\AiProviderSettings;
use App\Enum\FeedLanguage;
use App\Service\Curation\Recommendation\Llm\Completion\Model\CompletionRequestModel;
use App\Service\Curation\Recommendation\Llm\Prompt\Model\OutputLimitModel;
use App\Service\Curation\Recommendation\Llm\Prompt\RecommendationAnswerBudget;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\Support\SummaryLength;
use App\Service\Curation\Summary\Support\SummaryText;

final readonly class SummaryCompletionRequestFactory
{
    private const string ROLE = 'You summarize an article for a reader deciding whether to read it.'
        . ' Write one paragraph of 60 to 80 words. Its first sentence gives the most important point;'
        . ' the other sentences give what the middle and the end of the article add to it.'
        . ' Where a later passage says more about something than an earlier one, follow the later passage.'
        . ' Begin with the substance: no preamble such as "This article" or "The author", no heading, no list,'
        . ' no Markdown, no opinion of your own and nothing the article does not say.'
        . ' Reply with the summary alone.';

    public function __construct(private RecommendationAnswerBudget $answerBudget)
    {
    }

    public function create(AiProviderSettings $connection, SummaryRequestModel $request): CompletionRequestModel
    {
        $limit = OutputLimitModel::fromConnection($connection);

        return CompletionRequestModel::plainText(
            $connection->getModel() ?? '',
            [
                ['role' => 'system', 'content' => self::ROLE . ' ' . self::formatLanguageRule($request->language)],
                [
                    'role' => 'user',
                    'content' => 'Title: ' . $request->title . "\n\n" . SummaryText::fromSource($request->sourceText),
                ],
            ],
            $this->answerBudget->outputBoundTokensForAnswer(SummaryLength::MAX_ANSWER_TOKENS, $limit),
            $limit->reasoning,
            $connection->getTokenLimitParameter(),
        );
    }

    private static function formatLanguageRule(?FeedLanguage $language): string
    {
        return null === $language
            ? 'Write in the language of the article.'
            : sprintf('Write in %s.', $language->englishName());
    }
}
