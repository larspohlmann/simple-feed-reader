<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An entry's feed-declared media, stamped and read together: visual media to show and enclosures to play or
 * download. An empty list persists as null, the "no media" case.
 */
#[ORM\Embeddable]
final class EntryMedia
{
    /** @var list<array<string, mixed>>|null */
    #[ORM\Column(name: 'media', type: Types::JSON, nullable: true)]
    private ?array $media = null;

    /** @var list<array<string, mixed>>|null */
    #[ORM\Column(name: 'attachments', type: Types::JSON, nullable: true)]
    private ?array $attachments = null;

    #[ORM\Embedded(class: EntryChapters::class, columnPrefix: false)]
    private EntryChapters $chapters;

    public function __construct()
    {
        $this->chapters = new EntryChapters();
    }

    /** @return list<EntryChapter> */
    public function getChapters(): array
    {
        return $this->chapters->getChapters();
    }

    public function getChaptersUrl(): ?string
    {
        return $this->chapters->getUrl();
    }

    /** @param list<EntryChapter> $chapters */
    public function declareChapters(array $chapters, ?string $url): void
    {
        $this->chapters->declare($chapters, $url);
    }

    /** @param list<EntryChapter> $chapters */
    public function fillChapters(array $chapters): void
    {
        $this->chapters->fill($chapters);
    }

    /**
     * @param list<EntryMedium>     $media
     * @param list<EntryAttachment> $attachments
     */
    public function set(array $media, array $attachments): void
    {
        $this->media = StoredList::keepIfNotEmpty(self::toJsonList($media));
        $this->attachments = StoredList::keepIfNotEmpty(self::toJsonList($attachments));
    }

    /** A medium already held under the same url moves first, keeping what it records; attachments are untouched. */
    public function putFirst(EntryMedium $medium): void
    {
        $media = $this->getMedia();
        $isSameUrl = static fn (EntryMedium $held): bool => $held->url === $medium->url;
        $others = array_filter($media, static fn (EntryMedium $held): bool => !$isSameUrl($held));
        $this->media = StoredList::keepIfNotEmpty(
            self::toJsonList([array_find($media, $isSameUrl) ?? $medium, ...$others]),
        );
    }

    /** Removes every medium whose url matches, re-indexed; attachments are untouched. */
    public function removeUrl(string $url): void
    {
        if ($this->media === null) {
            return;
        }

        $remaining = array_values(array_filter(
            $this->media,
            static fn (array $medium): bool => ($medium['url'] ?? null) !== $url,
        ));
        $this->media = $remaining === [] ? null : $remaining;
    }

    /** @return list<EntryMedium> */
    public function getMedia(): array
    {
        return self::readMedia($this->media);
    }

    /**
     * @param list<array<string, mixed>>|null $stored
     *
     * @return list<EntryMedium>
     */
    public static function readMedia(?array $stored): array
    {
        return StoredList::read($stored, EntryMedium::isComplete(...), EntryMedium::fromStored(...));
    }

    /** @return list<EntryAttachment> */
    public function getAttachments(): array
    {
        return StoredList::read(
            $this->attachments,
            EntryAttachment::isComplete(...),
            EntryAttachment::fromStored(...),
        );
    }

    /**
     * Maps a media value-object list to the JSON arrays stored, exported, and
     * served — the one place that turns EntryMedium/EntryAttachment/EntryChapter into arrays,
     * shared by the entity, the API mapper, and the backup exporter.
     *
     * @param list<EntryMedium>|list<EntryAttachment>|list<EntryChapter> $items
     *
     * @return ($items is list<EntryChapter>
     *     ? list<array{startSeconds: int, title: string}>
     *     : list<array<string, string|int|true>>)
     */
    public static function toJsonList(array $items): array
    {
        return array_map(
            static fn (EntryMedium|EntryAttachment|EntryChapter $item): array => $item->jsonSerialize(),
            $items,
        );
    }
}
