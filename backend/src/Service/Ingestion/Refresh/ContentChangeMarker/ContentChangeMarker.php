<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\ContentChangeMarker;

use App\Service\Foundation\Clock\NaiveUtcClock;
use Psr\Log\LoggerInterface;

/**
 * Writes the last-import time to a static file the browser revalidates without touching PHP. Global on purpose: a
 * per-user marker in a public directory would leak when a named user reads. A write failure is logged and swallowed:
 * the marker is an optimisation, and the poll keeps a floor that fetches regardless.
 */
final readonly class ContentChangeMarker implements ContentChangeMarkerInterface
{
    public function __construct(
        private string $projectDir,
        private NaiveUtcClock $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function markChanged(): void
    {
        $directory = $this->projectDir . '/public/shared';
        if (!$this->ensureDirectory($directory)) {
            return;
        }
        $this->writeAtomically($directory, $directory . '/change-marker.json', $this->payload());
    }

    // UTC to the microsecond: the worker clock is not UTC on Strato, and two
    // imports can share a second. The microseconds also keep every write
    // distinct, which is the whole job of the marker.
    private function payload(): string
    {
        $lastUpdated = $this->clock->now()->format('Y-m-d\TH:i:s.u\Z');

        return json_encode(['lastUpdated' => $lastUpdated], \JSON_THROW_ON_ERROR);
    }

    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory) || @mkdir($directory, 0775, true) || is_dir($directory)) {
            return true;
        }
        $this->logger->warning('Change marker: cannot create {directory}', ['directory' => $directory]);

        return false;
    }

    // Temp file plus rename on the same filesystem, so a polling reader never
    // sees half a write. The marker is chmod'd readable because the web server
    // serves it as a different user than the one the refresh runs as.
    private function writeAtomically(string $directory, string $target, string $payload): void
    {
        $temporaryFile = @tempnam($directory, 'change-marker');
        if (false === $temporaryFile) {
            $this->logger->warning('Change marker: no temp file in {directory}', ['directory' => $directory]);

            return;
        }
        if (
            false !== @file_put_contents($temporaryFile, $payload)
            && @chmod($temporaryFile, 0644)
            && @rename($temporaryFile, $target)
        ) {
            return;
        }
        @unlink($temporaryFile);
        $this->logger->warning('Change marker: cannot write {target}', ['target' => $target]);
    }
}
