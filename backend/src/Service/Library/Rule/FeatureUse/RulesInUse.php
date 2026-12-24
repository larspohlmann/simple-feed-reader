<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\RuleRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class RulesInUse implements FeatureUseInterface
{
    public function __construct(private RuleRepository $rules)
    {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::MutedTerms];
    }

    public function isInUse(): bool
    {
        return $this->rules->hasRule();
    }
}
