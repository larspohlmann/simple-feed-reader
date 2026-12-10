<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Operations\Backup\BackupLineSerializer;
use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

trait SerializesBackupLines
{
    private static function lines(): BackupLineSerializer
    {
        $lines = self::getContainer()->get(BackupLineSerializer::class);
        self::assertInstanceOf(BackupLineSerializer::class, $lines);

        return $lines;
    }

    /** @param array<string, class-string<BackupLineInterface>> $classesByKind */
    private static function linesWithKinds(array $classesByKind): BackupLineSerializer
    {
        $serializer = self::getContainer()->get('serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        self::assertInstanceOf(NormalizerInterface::class, $serializer);
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        return new BackupLineSerializer($serializer, new FixedLineKinds($classesByKind));
    }
}
