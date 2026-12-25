<?php

declare(strict_types=1);

namespace App\Service\Content\Reader\Media;

use App\Service\Content\Reader\Media\EmbedProvider\EmbedProviderInterface;
use App\Service\Content\Reader\Media\Model\EmbedFrameModel;
use App\Service\Content\Reader\Media\Model\EmbedKind;
use App\Service\Content\Reader\Media\Model\EmbedTargetModel;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** The embed allow-list: a URL no provider claims resolves to null, and the sanitizer then drops its markup. */
final readonly class EmbedProviders
{
    /** @param iterable<EmbedProviderInterface> $providers */
    public function __construct(
        #[AutowireIterator('app.embed_provider')]
        private iterable $providers,
    ) {
    }

    public function resolve(string $url): ?EmbedTargetModel
    {
        foreach ($this->providers as $provider) {
            $target = $provider->target($url);
            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    /** Null for an address that is not one resolve() gives out. */
    public function findKind(string $playerUrl): ?EmbedKind
    {
        return array_find(
            $this->frames(),
            static fn (EmbedFrameModel $frame): bool => preg_match('~' . $frame->pattern . '~', $playerUrl) === 1,
        )?->kind;
    }

    /** @return list<EmbedFrameModel> sorted for a stable dump */
    public function frames(): array
    {
        $frames = [];
        foreach ($this->providers as $provider) {
            array_push($frames, ...$provider->frames());
        }
        usort(
            $frames,
            static fn (EmbedFrameModel $left, EmbedFrameModel $right): int => strcmp($left->pattern, $right->pattern),
        );

        return $frames;
    }

    /** The reader client's committed allow-list file. */
    public function allowlistJson(): string
    {
        return json_encode($this->frames(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n";
    }

    /** The case-insensitive regex readability keeps an in-body frame by, built from every provider's sourceHosts(). */
    public function videoEmbedRegex(): string
    {
        $hosts = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->sourceHosts() as $host) {
                $hosts[] = preg_quote($host, '#');
            }
        }

        return '#//(?:' . implode('|', $hosts) . ')#i';
    }
}
