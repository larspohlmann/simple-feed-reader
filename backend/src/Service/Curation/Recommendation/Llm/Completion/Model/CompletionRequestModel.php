<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\Llm\Completion\Model;

use App\Enum\TokenLimitParameter;

/**
 * What to ask a provider for, as one value: the messages imply how many items the reply covers, which sizes
 * `maxAnswerTokens`, so the bound cannot drift from the prompt it belongs to. A null schema asks for plain text.
 */
final readonly class CompletionRequestModel
{
    /** @param list<array{role: string, content: string}> $messages */
    public function __construct(
        public string $model,
        public array $messages,
        public int $maxAnswerTokens,
        public ?JsonSchemaModel $responseSchema,
        public Reasoning $reasoning,
        public TokenLimitParameter $tokenLimitParameter,
    ) {
    }

    /** @param list<array{role: string, content: string}> $messages */
    public static function plainText(
        string $model,
        array $messages,
        int $maxAnswerTokens,
        Reasoning $reasoning,
        TokenLimitParameter $tokenLimitParameter,
    ): self {
        return new self($model, $messages, $maxAnswerTokens, null, $reasoning, $tokenLimitParameter);
    }
}
