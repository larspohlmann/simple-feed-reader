<?php

declare(strict_types=1);

namespace App\Command\Input;

use App\Command\RefreshFeedsCommand;
use Symfony\Component\Console\Attribute\Option;

final class RefreshFeedsInput
{
    #[Option('Time budget in seconds')]
    public int $budget = RefreshFeedsCommand::DEFAULT_BUDGET_SECONDS;

    #[Option('Ignore the schedule (5-minute cooldown still applies)')]
    public bool $force = false;

    #[Option('Refresh a single feed by id')]
    public ?int $feed = null;

    #[Option('Refresh only feeds this user id subscribes to')]
    public ?int $user = null;

    #[Option('Skip retention pruning')]
    public bool $noPrune = false;
}
