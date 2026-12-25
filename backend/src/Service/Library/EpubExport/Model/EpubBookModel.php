<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

final readonly class EpubBookModel
{
    /**
     * @param list<EpubSectionModel> $sections
     * @param list<EpubImageModel>   $images
     */
    public function __construct(
        public string $identifier,
        public string $title,
        public string $locale,
        public \DateTimeImmutable $modifiedAt,
        public array $sections,
        public array $images,
    ) {
    }

    public function countArticles(): int
    {
        return array_sum(array_map(
            static fn (EpubSectionModel $section): int => \count($section->articles),
            $this->sections,
        ));
    }
}
