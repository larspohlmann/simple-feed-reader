<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Operations\Backup\Support\BackupSchema;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;

#[DiscriminatorMap(typeProperty: 'kind', mapping: [
    BackupSchema::KIND_SAVED_SEARCH => SavedSearchLine::class,
    BackupSchema::KIND_ENTRY_SHARE => EntryShareLine::class,
])]
interface BackupLineInterface
{
}
