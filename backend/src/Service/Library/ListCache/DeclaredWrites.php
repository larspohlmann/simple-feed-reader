<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Contracts\Service\ResetInterface;

final class DeclaredWrites implements ResetInterface
{
    private ?ListCacheWriteEffect $declaredEffect = null;

    private bool $hasReaderTableWrite = false;

    private bool $hasStaleViews = false;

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

    public function recordReaderTableWrite(): void
    {
        $this->hasReaderTableWrite = true;
    }

    public function hasReaderTableWrite(): bool
    {
        return $this->hasReaderTableWrite;
    }

    /** The response decision forgets the effect, so a write still under one was never recorded. */
    public function hasUndecidedReaderTableWrite(): bool
    {
        return $this->hasReaderTableWrite && $this->declaredEffect !== null;
    }

    public function recordStaleViews(): void
    {
        $this->hasStaleViews = true;
    }

    public function hasStaleViews(): bool
    {
        return $this->hasStaleViews;
    }

    public function reset(): void
    {
        $this->forgetDeclaredEffect();
        $this->hasReaderTableWrite = false;
        $this->hasStaleViews = false;
    }
}
