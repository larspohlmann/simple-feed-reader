<?php

declare(strict_types=1);

namespace App\Command\Input;

use Symfony\Component\Console\Attribute\Option;

final class RefreshFeedsInput
{
    /**
     * The host caps a run at 240 s and one feed can take ~120 s (5 redirect hops x 20 s), so a feed starting near the
     * budget still finishes, with room for the runner's margin and the pruning pass.
     */
    public const int DEFAULT_BUDGET_SECONDS = 120;

    #[Option('Time budget in seconds')]
    public int $budget = self::DEFAULT_BUDGET_SECONDS;

    #[Option('Ignore the schedule (5-minute cooldown still applies)')]
    public bool $force = false;

    #[Option('Refresh a single feed by id')]
    public ?int $feed = null;

    #[Option('Refresh only feeds this user id subscribes to')]
    public ?int $user = null;

    #[Option('Skip retention pruning')]
    public bool $noPrune = false;
}
