<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Entity\MutedTerm;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Support\MutedTermText;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;

final readonly class MutedTermModel
{
    private string $pattern;
    private string $literal;

    public function __construct(
        public int $id,
        public int $userId,
        public MutedTermKind $kind,
        public string $needle,
    ) {
        $this->pattern = match ($kind) {
            MutedTermKind::Words => MutedTermText::buildWordsPattern($needle),
            MutedTermKind::Title, MutedTermKind::Category => MutedTermText::buildTitlePattern($needle),
            MutedTermKind::Account => '',
        };
        $this->literal = MutedTermText::findLongestLiteral($needle);
    }

    public static function fromTerm(MutedTerm $term): self
    {
        return new self(
            $term->requireId(),
            $term->getUser()->requireId(),
            $term->getKind(),
            $term->getNormalizedTerm(),
        );
    }

    public function isMatchedBy(MutedEntryTextModel $text): bool
    {
        return match ($this->kind) {
            MutedTermKind::Words => '' !== $this->needle
                && ($this->isFoundIn($text->title) || $this->isFoundIn($text->summary)),
            MutedTermKind::Title => $this->isFoundIn($text->title),
            MutedTermKind::Account => $this->isAccountOf($text->handle),
            MutedTermKind::Category => $this->isFoundInAny($text->categories),
        };
    }

    public function findPrefilterFragment(): ?string
    {
        return match ($this->kind) {
            MutedTermKind::Words, MutedTermKind::Title, MutedTermKind::Category
                => MutedTermText::findPrefilterFragment($this->needle),
            MutedTermKind::Account => MutedTermText::findPrefilterFragment($this->accountName()),
        };
    }

    private function isFoundIn(string $field): bool
    {
        return str_contains($field, $this->literal) && 1 === preg_match($this->pattern, $field);
    }

    /** @param list<string> $fields */
    private function isFoundInAny(array $fields): bool
    {
        foreach ($fields as $field) {
            if ($this->isFoundIn($field)) {
                return true;
            }
        }

        return false;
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
