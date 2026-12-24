<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EntryLabelRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EntryLabelRepository::class)]
#[ORM\Table(name: 'entry_label')]
#[ORM\Index(name: 'idx_entry_label_entry', columns: ['entry_id'])]
final class EntryLabel
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Label::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private Label $label;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private Entry $entry;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $labeledAt;

    public function __construct(Label $label, Entry $entry, \DateTimeImmutable $labeledAt)
    {
        $this->label = $label;
        $this->entry = $entry;
        $this->labeledAt = $labeledAt;
    }

    public function getLabel(): Label
    {
        return $this->label;
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }

    public function getLabeledAt(): \DateTimeImmutable
    {
        return $this->labeledAt;
    }
}
