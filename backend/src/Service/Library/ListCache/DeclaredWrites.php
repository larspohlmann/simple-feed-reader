<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Contracts\Service\ResetInterface;

final class DeclaredWrites implements ResetInterface
{
    private ?ListCacheWriteEffect $declaredEffect = null;

    public function recordDeclaredEffect(ListCacheWriteEffect $effect): void
    {
        $this->declaredEffect = $effect;
    }

    public function findDeclaredEffect(): ?ListCacheWriteEffect
    {
        return $this->declaredEffect;
    }

    public function forgetDeclaredEffect(): void
    {
        $this->declaredEffect = null;
    }

    public function reset(): void
    {
        $this->forgetDeclaredEffect();
    }
}
