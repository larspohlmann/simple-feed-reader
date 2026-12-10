<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Operations\Backup\Dto\AccountLine;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Dto\EntryLine;
use App\Service\Operations\Backup\Dto\EntryStateLine;
use App\Service\Operations\Backup\Dto\FeedLine;
use App\Service\Operations\Backup\Dto\LabelLine;
use App\Service\Operations\Backup\Dto\SubscriptionLine;
use App\Service\Operations\Backup\Dto\TagLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\BackupLineOrderModel;
use App\Service\Operations\Backup\Pass\BackupPartGuard;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\GzipLineReader;
use App\Service\Operations\Backup\Support\LineField;

/**
 * Reads a backup front to back in the order BackupLineOrderModel admits. The footer's counts are the truncation
 * guard: a gzip cut at a line boundary would otherwise restore a partial account as a valid backup.
 */
final readonly class BackupReader
{
    public const int MAX_ENTRIES_PER_PART = 5000;
    public const int MAX_INFLATED_BYTES = 67_108_864;

    private const array COUNTED_KINDS = [
        BackupSchema::KIND_TAG,
        BackupSchema::KIND_LABEL,
        BackupSchema::KIND_SAVED_SEARCH,
        BackupSchema::KIND_FEED,
        BackupSchema::KIND_SUBSCRIPTION,
        BackupSchema::KIND_ENTRY,
        BackupSchema::KIND_ENTRY_STATE,
        BackupSchema::KIND_ENTRY_SHARE,
    ];

    public function __construct(
        private BackupLineSerializer $lines,
        private int $maxInflatedBytes = self::MAX_INFLATED_BYTES,
    ) {
    }

    /**
     * @return \Generator<int, object>
     */
    public function read(string $gzipBytes, ?int $restoringUserId = null): \Generator
    {
        $lineNumber = 0;
        $order = BackupLineOrderModel::beforeTheFirstLine();
        $counts = array_fill_keys(self::COUNTED_KINDS, 0);
        $accountSeen = false;
        $footerSeen = false;
        $header = null;
        $guard = null;
        $inflatedBytes = 0;

        // One line may not out-grow the whole part's budget, so the part ceiling bounds the line too.
        foreach (GzipLineReader::lines($gzipBytes, $this->maxInflatedBytes) as $line) {
            ++$lineNumber;
            $inflatedBytes += \strlen($line) + 1;
            $this->assertUnderByteCeiling($inflatedBytes);

            if ('' === $line) {
                continue;
            }

            if ($footerSeen) {
                throw new InvalidBackupException(sprintf('Line %d appears after the footer.', $lineNumber));
            }

            $decoded = $this->decodeLine($line, $lineNumber);
            $kind = LineField::string($decoded, 'kind');

            $order = $order->admit($kind, $lineNumber);

            if (BackupSchema::KIND_HEADER === $kind) {
                $this->assertKnownSchemaVersion($decoded);
                $header = $this->parseHeader($decoded);
                $guard = new BackupPartGuard($header);
                yield $header;
                continue;
            }

            $guard = $this->requireGuard($guard);

            if (BackupSchema::KIND_FOOTER === $kind) {
                $this->assertAccountSeen($header, $accountSeen);
                $this->verifyFooter($this->parseFooter($decoded), $counts);
                $footerSeen = true;
                continue;
            }

            $guard->seeKind($kind, $lineNumber);

            if (BackupSchema::KIND_ACCOUNT === $kind) {
                $accountSeen = true;
            }

            if (\in_array($kind, self::COUNTED_KINDS, true)) {
                ++$counts[$kind];
            }

            yield $this->toDto($kind, self::rebound($decoded, $restoringUserId));
        }

        if (!$footerSeen) {
            throw new InvalidBackupException('The file is truncated — the closing footer line is missing.');
        }
    }

    /**
     * Counted for every line before the blank-line skip, so a gzip of nothing
     * but newlines cannot inflate past the ceiling uncounted.
     */
    private function assertUnderByteCeiling(int $inflatedBytes): void
    {
        if ($inflatedBytes > $this->maxInflatedBytes) {
            throw new InvalidBackupException(
                sprintf('The backup inflates past %d bytes.', $this->maxInflatedBytes),
            );
        }
    }

    /**
     * The grammar guarantees a header precedes every other line, so a null
     * guard here means BackupLineOrderModel failed to do its job.
     */
    private function requireGuard(?BackupPartGuard $guard): BackupPartGuard
    {
        if (null === $guard) {
            throw new \LogicException('No header was read before this line.');
        }

        return $guard;
    }

    private function assertAccountSeen(?BackupHeader $header, bool $accountSeen): void
    {
        if (null === $header || !$header->isFoundation()) {
            return;
        }

        if (!$accountSeen) {
            throw new InvalidBackupException('The backup is missing its account line.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeLine(string $line, int $lineNumber): array
    {
        try {
            $decoded = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidBackupException(sprintf('Malformed JSON at line %d.', $lineNumber));
        }

        if (!\is_array($decoded)) {
            throw new InvalidBackupException(sprintf('Line %d is not a JSON object.', $lineNumber));
        }

        $fields = [];
        foreach ($decoded as $key => $value) {
            if (!\is_string($key)) {
                throw new InvalidBackupException(sprintf('Line %d is not a JSON object.', $lineNumber));
            }

            $fields[$key] = $value;
        }

        return $fields;
    }

    /**
     * An entry line's `url` is the article's and is never rebound.
     *
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    private static function rebound(array $decoded, ?int $restoringUserId): array
    {
        if (null === $restoringUserId) {
            return $decoded;
        }
        $feedKey = BackupSchema::KIND_FEED === $decoded['kind'] ? 'url' : 'feedUrl';
        if (\is_string($decoded[$feedKey] ?? null)) {
            $decoded[$feedKey] = SavedFeedUrl::rebound($decoded[$feedKey], $restoringUserId);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function toDto(string $kind, array $decoded): object
    {
        return match ($kind) {
            BackupSchema::KIND_ACCOUNT => AccountLine::fromLine($decoded),
            BackupSchema::KIND_TAG => TagLine::fromLine($decoded),
            BackupSchema::KIND_LABEL => LabelLine::fromLine($decoded),
            BackupSchema::KIND_FEED => FeedLine::fromLine($decoded),
            BackupSchema::KIND_SUBSCRIPTION => SubscriptionLine::fromLine($decoded),
            BackupSchema::KIND_ENTRY => EntryLine::fromLine($decoded),
            BackupSchema::KIND_ENTRY_STATE => EntryStateLine::fromLine($decoded),
            default => $this->lines->parseLine($decoded),
        };
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function parseHeader(array $decoded): BackupHeader
    {
        $header = $this->lines->parseLine($decoded);
        if (!$header instanceof BackupHeader) {
            throw new \LogicException('A header line did not parse to a header.');
        }

        return $header->requireCoherent();
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function parseFooter(array $decoded): FooterLine
    {
        $footer = $this->lines->parseLine($decoded);
        if (!$footer instanceof FooterLine) {
            throw new \LogicException('A footer line did not parse to a footer.');
        }

        return $footer;
    }

    /**
     * Checked from the raw line before the header is parsed, so a real version-2 file
     * reports its version rather than a missing "backupId".
     *
     * @param array<string, mixed> $decoded
     */
    private function assertKnownSchemaVersion(array $decoded): void
    {
        $schemaVersion = LineField::int($decoded, 'schemaVersion');
        if (BackupSchema::VERSION !== $schemaVersion) {
            throw new InvalidBackupException(sprintf(
                'Unsupported schema version %d; this instance reads version %d.',
                $schemaVersion,
                BackupSchema::VERSION,
            ));
        }
    }

    /**
     * A count key missing from the footer means zero: a file written before its kind existed (savedSearch) never
     * declares it. A missing key with lines of that kind read is still refused.
     *
     * @param array<string, int> $actualCounts
     */
    private function verifyFooter(FooterLine $footer, array $actualCounts): void
    {
        foreach (self::COUNTED_KINDS as $kind) {
            $expected = $footer->counts[$kind] ?? 0;
            if ($expected !== $actualCounts[$kind]) {
                throw new InvalidBackupException(sprintf(
                    'Footer count for "%s" is %s but %d lines were read.',
                    $kind,
                    \array_key_exists($kind, $footer->counts) ? (string) $expected : 'missing',
                    $actualCounts[$kind],
                ));
            }
        }
    }
}
