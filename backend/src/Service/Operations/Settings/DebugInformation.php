<?php

declare(strict_types=1);

namespace App\Service\Operations\Settings;

use App\Entity\User;
use App\Enum\DebugAudience;

final readonly class DebugInformation
{
    public function __construct(private InstanceSettings $settings)
    {
    }

    public function isShownTo(User $user): bool
    {
        return match ($this->settings->debugAudience()) {
            DebugAudience::Off => false,
            DebugAudience::Admins => $user->isAdmin(),
            DebugAudience::Everyone => true,
        };
    }
}
