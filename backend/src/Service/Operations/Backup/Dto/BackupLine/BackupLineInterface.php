<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Operations\Backup\Support\BackupSchema;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;

#[DiscriminatorMap(typeProperty: 'kind', mapping: [
    BackupSchema::KIND_SAVED_SEARCH => SavedSearchLine::class,
    BackupSchema::KIND_ENTRY_SHARE => EntryShareLine::class,
    BackupSchema::KIND_HEADER => BackupHeader::class,
    BackupSchema::KIND_FOOTER => FooterLine::class,
    BackupSchema::KIND_TAG => TagLine::class,
    BackupSchema::KIND_SUBSCRIPTION => SubscriptionLine::class,
    BackupSchema::KIND_FEED => FeedLine::class,
    BackupSchema::KIND_LABEL => LabelLine::class,
    BackupSchema::KIND_ENTRY_STATE => EntryStateLine::class,
    BackupSchema::KIND_ACCOUNT => AccountLine::class,
    BackupSchema::KIND_ENTRY => EntryLine::class,
])]
interface BackupLineInterface
{
}
