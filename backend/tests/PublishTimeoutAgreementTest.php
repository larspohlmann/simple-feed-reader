<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A publish request streams its video to the network before it answers, so nginx has to wait longer for those routes,
 * and only for those, in both production files and in the dev stack.
 */
final class PublishTimeoutAgreementTest extends TestCase
{
    private const int PUBLISH_SECONDS = 240;
    private const int STANDARD_SECONDS = 90;
    private const string LOCATION_PATTERN =
        '/^[ \t]*location[ \t]+(?:(=|~\*?|\^~)[ \t]*)?("[^"]*"|\S+)[ \t]*\{(.*?)^[ \t]*\}/ms';
    private const string TIMEOUT_PATTERN = '/^[ \t]*fastcgi_read_timeout\s+(\d+)s\s*;/m';

    private const array PRODUCTION_FILES = ['docker/web/http.conf', 'docker/web/tls.conf'];

    private const array PUBLISH_PATHS = [
        '/api/social/posts',
        '/api/entries/7/social/replies',
        '/api/entries/7/social/quotes',
    ];

    private const array OTHER_PATHS = [
        '/api/social/media',
        '/api/entries',
        '/api/social/posts/7',
        '/api/entries/7/social/replies/7',
        '/api/entries/x/social/quotes',
    ];

    protected function setUp(): void
    {
        if (!is_dir(\dirname(__DIR__, 2) . '/docker')) {
            self::markTestSkipped('The repo-root docker/ tree is not mounted here; the host and CI legs check it.');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function productionFiles(): iterable
    {
        foreach (self::PRODUCTION_FILES as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('productionFiles')]
    public function testOnlyThePublishRoutesGetTheLongTimeout(string $file): void
    {
        $seconds = [];
        foreach ([...self::PUBLISH_PATHS, ...self::OTHER_PATHS] as $path) {
            $seconds[$path] = $this->readTimeout($this->selectLocationBody($file, $path));
        }

        self::assertSame([
            ...array_fill_keys(self::PUBLISH_PATHS, self::PUBLISH_SECONDS),
            ...array_fill_keys(self::OTHER_PATHS, self::STANDARD_SECONDS),
        ], $seconds);
    }

    #[DataProvider('productionFiles')]
    public function testThePublishLocationHandsOnLikeTheApiLocation(string $file): void
    {
        self::assertSame(
            $this->listDirectivesButTimeout($this->selectLocationBody($file, '/api/entries')),
            $this->listDirectivesButTimeout($this->selectLocationBody($file, '/api/social/posts')),
        );
    }

    public function testTheDevStackWaitsAtLeastAsLong(): void
    {
        self::assertGreaterThanOrEqual(
            self::PUBLISH_SECONDS,
            $this->readTimeout($this->selectLocationBody('docker/nginx/default.conf', '/index.php')),
        );
    }

    /** As nginx picks it: an exact match, else the first matching regex unless the longest prefix is "^~", else that. */
    private function selectLocationBody(string $file, string $path): string
    {
        $contents = file_get_contents(\dirname(__DIR__, 2) . '/' . $file);
        self::assertIsString($contents, sprintf('Cannot read %s', $file));
        preg_match_all(self::LOCATION_PATTERN, $contents, $locations, PREG_SET_ORDER);

        $longestPrefix = '';
        $prefixBody = null;
        $regexBody = null;
        $skipsRegexes = false;
        foreach ($locations as [, $modifier, $pattern, $body]) {
            $pattern = trim($pattern, '"');
            if ('=' === $modifier && $pattern === $path) {
                return $body;
            }
            if (str_starts_with($modifier, '~')) {
                $flags = '~*' === $modifier ? 'i' : '';
                $regexBody ??= 1 === preg_match('#' . $pattern . '#' . $flags, $path) ? $body : null;
            } elseif (
                '=' !== $modifier && str_starts_with($path, $pattern)
                && \strlen($pattern) > \strlen($longestPrefix)
            ) {
                [$longestPrefix, $prefixBody, $skipsRegexes] = [$pattern, $body, '^~' === $modifier];
            }
        }
        $selected = $skipsRegexes ? $prefixBody : $regexBody ?? $prefixBody;
        self::assertNotNull($selected, sprintf('No location of %s serves %s', $file, $path));

        return $selected;
    }

    private function readTimeout(string $body): int
    {
        preg_match_all(self::TIMEOUT_PATTERN, $body, $matches);
        self::assertCount(1, $matches[1], 'Not exactly one fastcgi_read_timeout: ' . $body);

        return (int) $matches[1][0];
    }

    /** @return list<string> */
    private function listDirectivesButTimeout(string $body): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode("\n", $body)),
            static fn (string $line): bool => '' !== $line
                && !str_starts_with($line, '#')
                && !str_starts_with($line, 'fastcgi_read_timeout'),
        ));
    }
}
