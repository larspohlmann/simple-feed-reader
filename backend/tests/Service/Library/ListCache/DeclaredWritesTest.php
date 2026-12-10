<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\DeclaredWrites;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use PHPUnit\Framework\TestCase;

final class DeclaredWritesTest extends TestCase
{
    public function testNothingIsDeclaredUntilAnEffectIsRecorded(): void
    {
        self::assertNull(new DeclaredWrites()->findDeclaredEffect());
    }

    public function testTheRecordedEffectIsFound(): void
    {
        $declaredWrites = new DeclaredWrites();

        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        self::assertSame(ListCacheWriteEffect::ReadState, $declaredWrites->findDeclaredEffect());
    }

    public function testResetForgetsTheDeclaredEffect(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReaderWide);

        $declaredWrites->reset();

        self::assertNull($declaredWrites->findDeclaredEffect());
    }

    public function testForgettingTheDeclaredEffectLeavesNothingDeclared(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReaderWide);

        $declaredWrites->forgetDeclaredEffect();

        self::assertNull($declaredWrites->findDeclaredEffect());
    }

    public function testNoReaderTableIsWrittenUntilAWriteIsRecorded(): void
    {
        self::assertFalse(new DeclaredWrites()->hasReaderTableWrite());
    }

    public function testAReaderTableWriteOutlivesTheForgottenDeclaration(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);

        $declaredWrites->recordReaderTableWrite();
        $declaredWrites->forgetDeclaredEffect();

        self::assertTrue($declaredWrites->hasReaderTableWrite());
    }

    public function testResetForgetsTheReaderTableWrite(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordReaderTableWrite();

        $declaredWrites->reset();

        self::assertFalse($declaredWrites->hasReaderTableWrite());
    }
}
