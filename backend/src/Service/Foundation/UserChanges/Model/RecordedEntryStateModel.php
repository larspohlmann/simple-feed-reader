<?php

declare(strict_types=1);

namespace App\Service\Foundation\UserChanges\Model;

final readonly class RecordedEntryStateModel
{
    public function __construct(
        public int $entryId,
        public ?bool $isHidden,
        public ?bool $isViewed,
    ) {
    }

    public static function fromReadEntry(int $entryId): self
    {
        return new self($entryId, true, null);
    }

    /** @param array<array-key, mixed> $payload */
    public static function fromPayload(int $entryId, array $payload): self
    {
        $hidden = $payload['hidden'] ?? null;
        $viewed = $payload['viewed'] ?? null;

        return new self($entryId, \is_bool($hidden) ? $hidden : null, \is_bool($viewed) ? $viewed : null);
    }

    public function hasFlag(): bool
    {
        return $this->isHidden !== null || $this->isViewed !== null;
    }

    /** @return array{hidden: ?bool, viewed: ?bool} */
    public function toPayload(): array
    {
        return ['hidden' => $this->isHidden, 'viewed' => $this->isViewed];
    }
}
