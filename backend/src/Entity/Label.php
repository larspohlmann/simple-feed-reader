<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LabelRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LabelRepository::class)]
#[ORM\Table(name: 'label')]
#[ORM\UniqueConstraint(name: 'uniq_label_user_name', columns: ['user_id', 'name'])]
final class Label
{
    use PersistedId;

    public const int NAME_MAX_LENGTH = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** `utf8mb4_0900_bin`: byte-exact and NO PAD, like tag names. */
    #[ORM\Column(length: self::NAME_MAX_LENGTH, options: ['collation' => 'utf8mb4_0900_bin'])]
    private string $name;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $favoritesPosition = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $keptPosition = 0;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $color = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $icon = null;

    public function __construct(User $user, string $name)
    {
        $this->user = $user;
        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPositions(): LabelPositions
    {
        return new LabelPositions($this->position, $this->favoritesPosition, $this->keptPosition);
    }

    public function moveTo(LabelPositions $positions): void
    {
        $this->position = $positions->labeled;
        $this->favoritesPosition = $positions->favorites;
        $this->keptPosition = $positions->kept;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function getStyle(): LabelStyle
    {
        return new LabelStyle($this->color, $this->icon);
    }

    public function restyle(LabelStyle $style): void
    {
        $this->color = $style->color;
        $this->icon = $style->icon;
    }
}
