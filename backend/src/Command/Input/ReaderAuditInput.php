<?php

declare(strict_types=1);

namespace App\Command\Input;

use Symfony\Component\Console\Attribute\Option;

final class ReaderAuditInput
{
    #[Option('Account id or email; defaults to the widest subscriber')]
    public ?string $user = null;

    #[Option('Articles to audit in total')]
    public int $limit = 1000;

    #[Option('Cap per feed')]
    public int $perFeed = 8;

    #[Option('Sample seed; shards share it')]
    public int $seed = 20260831;

    #[Option('Sample entries stored before this instant; shards share it')]
    public ?string $before = null;

    #[Option('Audit these entry ids instead of drawing a sample')]
    public ?string $entries = null;

    #[Option('Split the sample into this many runs')]
    public int $shards = 1;

    #[Option('Which shard this process runs, from 0')]
    public int $shard = 0;

    #[Option('SPA origin the report links to')]
    public string $baseUrl = 'http://localhost:4200';

    #[Option('JSONL file to write')]
    public string $out = 'var/reader-audit/findings.jsonl';
}
