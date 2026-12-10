<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Operations\Backup\Dto\BackupLine\BackupLineInterface;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;

/** Maps line kinds to the classes a test names, in place of the attribute map on BackupLineInterface. */
final readonly class FixedLineKinds implements ClassDiscriminatorResolverInterface
{
    /** @param array<string, class-string<BackupLineInterface>> $classesByKind */
    public function __construct(private array $classesByKind)
    {
    }

    public function getMappingForClass(string $class): ClassDiscriminatorMapping
    {
        return new ClassDiscriminatorMapping('kind', $this->classesByKind);
    }

    public function getMappingForMappedObject(object|string $object): ?ClassDiscriminatorMapping
    {
        return null;
    }

    public function getTypeForMappedObject(object|string $object): ?string
    {
        return null;
    }
}
