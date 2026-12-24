<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Entity\Rule;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Support\RuleText;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;

final readonly class RuleModel
{
    private string $pattern;
    private string $literal;

    /** @param list<int>|null $feedIds null for all feeds, empty for no feed at all */
    public function __construct(
        public int $id,
        public int $userId,
        public RuleAction $action,
        public RuleConditionKind $kind,
        public string $needle,
        public ?array $feedIds,
    ) {
        $this->pattern = match ($kind) {
            RuleConditionKind::Words => RuleText::buildWordsPattern($needle),
            RuleConditionKind::Title, RuleConditionKind::Category => RuleText::buildTitlePattern($needle),
            RuleConditionKind::Account => '',
        };
        $this->literal = RuleText::findLongestLiteral($needle);
    }

    /** @param list<int>|null $feedIds */
    public static function fromRule(Rule $rule, ?array $feedIds): self
    {
        return new self(
            $rule->requireId(),
            $rule->getUser()->requireId(),
            $rule->getAction(),
            $rule->getKind(),
            $rule->getNormalizedTerm(),
            $feedIds,
        );
    }

    /** Of the rules with one key, the first match counts. */
    public function buildOutcomeKey(): string
    {
        return $this->userId . ' ' . $this->action->value;
    }

    public function isForFeed(int $feedId): bool
    {
        return null === $this->feedIds || \in_array($feedId, $this->feedIds, true);
    }

    public function isMatchedBy(EntryTextModel $text): bool
    {
        return match ($this->kind) {
            RuleConditionKind::Words => '' !== $this->needle
                && ($this->isFoundIn($text->title) || $this->isFoundIn($text->summary)),
            RuleConditionKind::Title => $this->isFoundIn($text->title),
            RuleConditionKind::Account => $this->isAccountOf($text->handle),
            RuleConditionKind::Category => array_any($text->categories, $this->isFoundIn(...)),
        };
    }

    public function findPrefilterFragment(): ?string
    {
        return match ($this->kind) {
            RuleConditionKind::Words, RuleConditionKind::Title, RuleConditionKind::Category
                => RuleText::findPrefilterFragment($this->needle),
            RuleConditionKind::Account => RuleText::findPrefilterFragment($this->accountName()),
        };
    }

    private function isFoundIn(string $field): bool
    {
        return str_contains($field, $this->literal) && 1 === preg_match($this->pattern, $field);
    }

    private function accountName(): string
    {
        $name = strstr($this->needle, '@', true);

        return false === $name ? $this->needle : $name;
    }

    private function isAccountOf(?AuthorHandleModel $handle): bool
    {
        if (null === $handle) {
            return false;
        }
        if (str_contains($this->needle, '@') || str_contains($this->needle, '.')) {
            return $this->needle === $handle->full;
        }

        return $this->needle === $handle->name;
    }
}
