<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** This rule sets its label on this entry; the label itself is the EntryLabel, which one set by hand shares. */
#[ORM\Entity]
#[ORM\Table(name: 'entry_label_rule')]
#[ORM\Index(name: 'idx_entry_label_rule_entry', columns: ['entry_id'])]
final class EntryLabelRule
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Rule::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private Rule $rule;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Entry::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private Entry $entry;

    public function __construct(Rule $rule, Entry $entry)
    {
        $this->rule = $rule;
        $this->entry = $entry;
    }

    public function getRule(): Rule
    {
        return $this->rule;
    }

    public function getEntry(): Entry
    {
        return $this->entry;
    }
}
