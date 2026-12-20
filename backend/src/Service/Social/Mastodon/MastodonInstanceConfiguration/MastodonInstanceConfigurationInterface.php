<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\MastodonInstanceConfiguration;

use App\Entity\SocialAccount;
use App\Service\Social\Mastodon\Model\MastodonInstanceLimitsModel;

interface MastodonInstanceConfigurationInterface
{
    /** Never fails: what the instance does not say, or cannot be asked, holds Mastodon's defaults. */
    public function readLimits(SocialAccount $account): MastodonInstanceLimitsModel;
}
