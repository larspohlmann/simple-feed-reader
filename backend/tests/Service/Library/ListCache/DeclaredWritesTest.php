<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\DeclaredWrites;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use PHPUnit\Framework\TestCase;

final class DeclaredWritesTest extends TestCase
{
    public function testARequestIsUndeclaredUntilAnEffectIsRecorded(): void
    {
        self::assertSame(ListCacheWriteEffect::Undeclared, new DeclaredWrites()->readDeclaredEffect());
    }

    public function testTheRecordedEffectIsRead(): void
    {
        $declaredWrites = new DeclaredWrites();

        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        self::assertSame(ListCacheWriteEffect::ReadState, $declaredWrites->readDeclaredEffect());
    }

    public function testResetLeavesTheRequestUndeclared(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReaderWide);

        $declaredWrites->reset();

        self::assertSame(ListCacheWriteEffect::Undeclared, $declaredWrites->readDeclaredEffect());
    }

    public function testADecidedResponseLeavesLaterWritesUndeclared(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReaderWide);

        $declaredWrites->markDecided();

        self::assertSame(ListCacheWriteEffect::Undeclared, $declaredWrites->readDeclaredEffect());
    }

    public function testNoReaderTableIsWrittenUntilAWriteIsRecorded(): void
    {
        self::assertFalse(new DeclaredWrites()->hasReaderTableWrite());
    }

    public function testAReaderTableWriteOutlivesTheDecision(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::RecordedByService);

        $declaredWrites->recordReaderTableWrite();
        $declaredWrites->markDecided();

        self::assertTrue($declaredWrites->hasReaderTableWrite());
    }

    public function testResetForgetsTheReaderTableWrite(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordReaderTableWrite();

        $declaredWrites->reset();

        self::assertFalse($declaredWrites->hasReaderTableWrite());
    }

    public function testAReaderTableWriteUnderTheDeclarationIsUndecided(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        $declaredWrites->recordReaderTableWrite();

        self::assertTrue($declaredWrites->hasUndecidedReaderTableWrite());
    }

    public function testADecidedResponseLeavesNoUndecidedWrite(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReadState);
        $declaredWrites->recordReaderTableWrite();

        $declaredWrites->markDecided();

        self::assertFalse($declaredWrites->hasUndecidedReaderTableWrite());
    }

    public function testADeclarationWithoutAReaderTableWriteIsNotUndecided(): void
    {
        $declaredWrites = new DeclaredWrites();
        $declaredWrites->recordDeclaredEffect(ListCacheWriteEffect::ReadState);

        self::assertFalse($declaredWrites->hasUndecidedReaderTableWrite());
    }
}
