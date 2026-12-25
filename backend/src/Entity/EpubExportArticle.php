<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EpubExportArticleRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EpubExportArticleRepository::class)]
#[ORM\Table(name: 'epub_export_article')]
#[ORM\UniqueConstraint(name: 'uniq_epub_export_article', columns: ['export_id', 'entry_id'])]
final class EpubExportArticle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: EpubExport::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EpubExport $export;

    #[ORM\ManyToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Entry $entry;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(name: 'is_prepared', options: ['default' => false])]
    private bool $isPrepared = false;

    #[ORM\Column(options: ['default' => 0])]
    private int $starts = 0;

    public function __construct(EpubExport $export, Entry $entry, int $position)
    {
        $this->export = $export;
        $this->entry = $entry;
        $this->position = $position;
    }

    public function getExport(): EpubExport
    {
        return $this->export;
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getStarts(): int
    {
        return $this->starts;
    }

    public function hasReachedMaxStarts(): bool
    {
        return $this->starts >= EpubExport::MAX_STARTS;
    }

    public function isPrepared(): bool
    {
        return $this->isPrepared;
    }

    public function recordStart(): void
    {
        $this->starts++;
    }

    public function markPrepared(): void
    {
        $this->isPrepared = true;
    }

    public function resetStarts(): void
    {
        $this->starts = 0;
    }
}
