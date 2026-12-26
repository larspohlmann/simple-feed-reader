<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * php-var holds the logs, cache pools and a SQLite install's database, jwt-keys the signing keys: in the production
 * stack only the containers that run the app may mount them, so no web server can ever hand them out.
 */
final class PrivateVolumeMountTest extends TestCase
{
    private const string COMPOSE_FILE = 'docker-compose.prod.yml';
    private const array PRIVATE_VOLUMES = ['php-var', 'jwt-keys'];
    private const array APP_SERVICES = ['php', 'worker'];

    public function testOnlyTheAppContainersMountThePrivateVolumes(): void
    {
        $mounts = $this->privateMountsByService();

        $breaches = [];
        foreach (array_diff_key($mounts, array_flip(self::APP_SERVICES)) as $service => $volumes) {
            foreach ($volumes as $volume) {
                $breaches[] = sprintf('service "%s" mounts volume "%s"', $service, $volume);
            }
        }

        self::assertSame([], $breaches, 'Only php and worker may mount the private volumes.');
        foreach (self::APP_SERVICES as $service) {
            self::assertEqualsCanonicalizing(
                self::PRIVATE_VOLUMES,
                $mounts[$service] ?? [],
                'The volume names here are out of date.',
            );
        }
    }

    /**
     * The app container mounts only backend/, without the compose file, so this runs on the host and in CI.
     *
     * @return array<string, list<string>>
     */
    private function privateMountsByService(): array
    {
        $path = \dirname(__DIR__, 2) . '/' . self::COMPOSE_FILE;
        if (!is_dir(\dirname(__DIR__, 2) . '/docker')) {
            self::markTestSkipped('The repository root is not mounted here (e.g. inside the app container).');
        }

        $compose = Yaml::parseFile($path);
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);

        $mounts = [];
        foreach ($compose['services'] as $service => $definition) {
            self::assertIsArray($definition);
            $volumes = $definition['volumes'] ?? [];
            self::assertIsArray($volumes);
            $sources = array_map($this->sourceOf(...), array_values($volumes));
            $mounts[(string) $service] = array_values(array_intersect($sources, self::PRIVATE_VOLUMES));
        }

        return $mounts;
    }

    /** Compose writes a mount as "source:target[:mode]" or as a map with a source. */
    private function sourceOf(mixed $mount): string
    {
        $source = \is_array($mount) ? ($mount['source'] ?? '') : $mount;
        self::assertIsString($source);

        return explode(':', $source)[0];
    }
}
