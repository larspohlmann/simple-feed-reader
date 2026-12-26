<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\RuleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: RuleRepository::class)]
#[ORM\Table(name: 'rule')]
#[ORM\Index(name: 'idx_rule_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_rule_label', columns: ['label_id'])]
#[ORM\UniqueConstraint(
    name: 'uniq_rule_user_action_target_kind_term',
    columns: ['user_id', 'action', 'action_target_id', 'kind', 'normalized_term'],
)]
final class Rule
{
    use PersistedId;

    public const int TERM_MAX_LENGTH = 100;

    /** Above every entry id: the highest value the signed INT column takes. */
    private const int OPEN_BACKFILL_CEILING = 2147483647;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 16, enumType: RuleAction::class, options: ['default' => RuleAction::Mute->value])]
    private RuleAction $action;

    #[ORM\ManyToOne(targetEntity: Label::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Label $label = null;

    /** The label's id, or 0 for an action without one: a unique index lets NULLs repeat. */
    #[ORM\Column(name: 'action_target_id', options: ['default' => 0])]
    private int $actionTargetId = 0;

    #[ORM\Column(length: 16, enumType: RuleConditionKind::class)]
    private RuleConditionKind $kind;

    #[ORM\Column(length: self::TERM_MAX_LENGTH)]
    private string $term;

    /** `utf8mb4_0900_bin`: byte-exact and NO PAD; 255 wide because lower-casing can lengthen a term. */
    #[ORM\Column(name: 'normalized_term', length: 255, options: ['collation' => 'utf8mb4_0900_bin'])]
    private string $normalizedTerm;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'matched_up_to_entry_id', options: ['default' => 0])]
    private int $matchedUpToEntryId = 0;

    #[ORM\Column(name: 'backfill_ceiling_entry_id', options: ['default' => 0])]
    private int $backfillCeilingEntryId = 0;

    #[ORM\Column(options: ['default' => true])]
    private bool $allFeeds = true;

    #[ORM\Column(name: 'include_in_digest', options: ['default' => false])]
    private bool $includeInDigest = false;

    /** @var Collection<int, Subscription> */
    #[ORM\ManyToMany(targetEntity: Subscription::class)]
    #[ORM\JoinTable(name: 'rule_subscription')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $subscriptions;

    public function __construct(
        User $user,
        RuleAction $action,
        RuleConditionKind $kind,
        string $term,
        string $normalizedTerm,
        \DateTimeImmutable $createdAt,
        ?Label $label = null,
    ) {
        $this->user = $user;
        $this->action = $action;
        $this->kind = $kind;
        $this->term = $term;
        $this->normalizedTerm = $normalizedTerm;
        $this->createdAt = $createdAt;
        $this->label = $label;
        $this->actionTargetId = $label?->requireId() ?? 0;
        $this->subscriptions = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getAction(): RuleAction
    {
        return $this->action;
    }

    public function getLabel(): ?Label
    {
        return $this->label;
    }

    public function getActionTargetId(): int
    {
        return $this->actionTargetId;
    }

    public function getKind(): RuleConditionKind
    {
        return $this->kind;
    }

    public function getTerm(): string
    {
        return $this->term;
    }

    public function getNormalizedTerm(): string
    {
        return $this->normalizedTerm;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** Takes the action, label, kind and term of $draft, a rule that is never stored itself. */
    public function redefine(self $draft): void
    {
        $this->action = $draft->action;
        $this->label = $draft->label;
        $this->actionTargetId = $draft->actionTargetId;
        $this->kind = $draft->kind;
        $this->term = $draft->term;
        $this->normalizedTerm = $draft->normalizedTerm;
    }

    public function getMatchedUpToEntryId(): int
    {
        return $this->matchedUpToEntryId;
    }

    public function getBackfillCeilingEntryId(): int
    {
        return $this->backfillCeilingEntryId;
    }

    public function isForAllFeeds(): bool
    {
        return $this->allFeeds;
    }

    public function isIncludeInDigest(): bool
    {
        return $this->includeInDigest;
    }

    public function setIncludeInDigest(bool $includeInDigest): void
    {
        $this->includeInDigest = $includeInDigest;
    }

    /** @return list<Subscription> empty for a rule on all feeds, and for one with no feed left */
    public function getSubscriptions(): array
    {
        return array_values($this->subscriptions->toArray());
    }

    /** @return list<int> */
    public function getSubscriptionIds(): array
    {
        return array_map(
            static fn (Subscription $subscription): int => $subscription->requireId(),
            $this->getSubscriptions(),
        );
    }

    /** @param list<Subscription> $subscriptions may be empty: a rule with no feed left */
    public function restrictToSubscriptions(array $subscriptions): void
    {
        $this->allFeeds = false;
        foreach ($this->subscriptions->toArray() as $chosen) {
            if (!\in_array($chosen, $subscriptions, true)) {
                $this->subscriptions->removeElement($chosen);
            }
        }
        foreach ($subscriptions as $subscription) {
            $this->addSubscription($subscription);
        }
    }

    public function applyToAllFeeds(): void
    {
        $this->allFeeds = true;
        $this->subscriptions->clear();
    }

    public function addSubscription(Subscription $subscription): void
    {
        if (!$this->subscriptions->contains($subscription)) {
            $this->subscriptions->add($subscription);
        }
    }

    public function isBackfilling(): bool
    {
        return $this->matchedUpToEntryId < $this->backfillCeilingEntryId;
    }

    /** Leaves the ceiling open: only the first slice, which runs once this is committed, can tell it. */
    public function startBackfill(): void
    {
        $this->backfillCeilingEntryId = self::OPEN_BACKFILL_CEILING;
        $this->matchedUpToEntryId = 0;
    }

    public function hasOpenBackfillCeiling(): bool
    {
        return self::OPEN_BACKFILL_CEILING === $this->backfillCeilingEntryId;
    }

    public function fixBackfillCeiling(int $newestEntryId): void
    {
        $this->backfillCeilingEntryId = $newestEntryId;
    }

    public function advanceMatchedUpTo(int $entryId): void
    {
        $this->matchedUpToEntryId = max($this->matchedUpToEntryId, $entryId);
    }
}
