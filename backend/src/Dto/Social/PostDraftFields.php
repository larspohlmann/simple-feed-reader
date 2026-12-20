<?php

declare(strict_types=1);

namespace App\Dto\Social;

use App\Service\Social\Publishing\Model\MediaReferenceModel;
use App\Service\Social\Publishing\Model\PostDraftModel;
use Symfony\Component\Validator\Constraints as Assert;

trait PostDraftFields
{
    #[Assert\Choice(choices: PostDraftModel::VISIBILITIES)]
    public ?string $visibility = null;

    #[Assert\Length(max: 500)]
    public ?string $contentWarning = null;

    #[Assert\Regex('/^[a-z]{2,3}$/')]
    public ?string $language = null;

    #[Assert\Uuid]
    public ?string $idempotencyKey = null;

    #[Assert\Positive]
    public ?int $accountId = null;

    /** @var list<PostMediaItem> */
    #[Assert\Valid]
    #[Assert\Count(max: 10)]
    #[Assert\Unique(message: 'Each image can be attached once.', normalizer: [PostMediaItem::class, 'readId'])]
    public array $media = [];

    #[Assert\IsTrue(message: 'Write some text or attach an image.')]
    public function hasTextOrMedia(): bool
    {
        return '' !== trim($this->draftText()) || [] !== $this->media;
    }

    abstract private function draftText(): string;

    private function buildDraft(): PostDraftModel
    {
        return new PostDraftModel(
            $this->draftText(),
            $this->visibility,
            $this->contentWarning,
            $this->language,
            $this->idempotencyKey,
            array_map(static fn (PostMediaItem $item): MediaReferenceModel => $item->toReference(), $this->media),
        );
    }
}
