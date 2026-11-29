<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Model;

use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\BackupLineOrderModel;
use PHPUnit\Framework\TestCase;

final class BackupLineOrderModelTest extends TestCase
{
    public function testTheFirstLineMustBeAHeader(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('The first line must be a header.');

        (void) BackupLineOrderModel::beforeTheFirstLine()->admit('account', 1);
    }

    public function testAnUnknownKindIsRefusedBeforeTheFirstLineRule(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 1 has an unknown kind "bogus".');

        (void) BackupLineOrderModel::beforeTheFirstLine()->admit('bogus', 1);
    }

    public function testAnUnknownKindLaterNamesItsLine(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 3 has an unknown kind "bogus".');

        (void) BackupLineOrderModel::beforeTheFirstLine()->admit('header', 1)->admit('account', 2)->admit('bogus', 3);
    }

    public function testARankMayNotMoveBackwards(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 4 is out of order.');

        (void) BackupLineOrderModel::beforeTheFirstLine()
            ->admit('header', 1)
            ->admit('account', 2)
            ->admit('feed', 3)
            ->admit('tag', 4);
    }

    public function testALabelMayNotFollowASavedSearch(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 4 is out of order.');

        (void) BackupLineOrderModel::beforeTheFirstLine()
            ->admit('header', 1)
            ->admit('account', 2)
            ->admit('savedSearch', 3)
            ->admit('label', 4);
    }

    public function testATagMayNotFollowALabel(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 4 is out of order.');

        (void) BackupLineOrderModel::beforeTheFirstLine()
            ->admit('header', 1)
            ->admit('account', 2)
            ->admit('label', 3)
            ->admit('tag', 4);
    }

    public function testASingletonKindMayNotRepeat(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Line 3 repeats the singleton kind "account".');

        (void) BackupLineOrderModel::beforeTheFirstLine()->admit('header', 1)->admit('account', 2)->admit('account', 3);
    }

    public function testARepeatableKindMayRepeatAndTheFooterCloses(): void
    {
        $this->expectNotToPerformAssertions();

        (void) BackupLineOrderModel::beforeTheFirstLine()
            ->admit('header', 1)
            ->admit('account', 2)
            ->admit('feed', 3)
            ->admit('feed', 4)
            ->admit('footer', 5);
    }

    public function testAdmittingLeavesTheEarlierOrderAsItWas(): void
    {
        $start = BackupLineOrderModel::beforeTheFirstLine();
        (void) $start->admit('header', 1);

        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('The first line must be a header.');

        (void) $start->admit('account', 2);
    }
}
