<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Entity\MutedTerm;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Support\MutedTermText;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;

final readonly class MutedTermModel
{
    private bool $needsWordBoundaries;

    public function __construct(
        public int $id,
        public int $userId,
        public MutedTermKind $kind,
        public string $needle,
    ) {
        $this->needsWordBoundaries = MutedTermText::needsWordBoundaries($needle);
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
            MutedTermKind::Words => $this->needsWordBoundaries
                ? MutedTermText::hasWholeWords($text->words, $this->needle)
                : MutedTermText::hasText($text->words, $this->needle),
            MutedTermKind::Title => $this->needle === $text->title,
            MutedTermKind::Account => $this->isAccountOf($text->handle),
        };
    }

    public function findPrefilterFragment(): ?string
    {
        return match ($this->kind) {
            MutedTermKind::Words, MutedTermKind::Title => MutedTermText::findPrefilterFragment($this->needle),
            MutedTermKind::Account => MutedTermText::findPrefilterFragment($this->accountName()),
        };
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
