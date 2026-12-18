<?php

declare(strict_types=1);

namespace App\Service\Content\Reader;

use App\Service\Foundation\Html\Support\JsonLd;
use App\Service\Foundation\Html\Support\MetaTags;
use Psr\Clock\ClockInterface;

final readonly class PublicationDate
{
    private const string EARLIEST = '1990-01-01T00:00:00Z';
    private const string LEAD = 'PT14H';
    private const string ISO_8601 = '/^(\d{4})-(\d{2})-(\d{2})'
        . '(?:[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?)?$/';
    private const array ARTICLE_TYPES = [
        'Article', 'AdvertiserContentArticle', 'NewsArticle', 'AnalysisNewsArticle', 'AskPublicNewsArticle',
        'BackgroundNewsArticle', 'OpinionNewsArticle', 'ReportageNewsArticle', 'ReviewNewsArticle', 'Report',
        'SatiricalArticle', 'ScholarlyArticle', 'MedicalScholarlyArticle', 'SocialMediaPosting', 'BlogPosting',
        'LiveBlogPosting', 'DiscussionForumPosting', 'TechArticle', 'APIReference',
    ];

    public function __construct(private ClockInterface $clock)
    {
    }

    public function findPublishedAt(\Dom\HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable
    {
        return $this->findInJsonLd($rawDocument, $pageUrl)
            ?? $this->parsePlausible(MetaTags::contentByKey($rawDocument)['article:published_time'] ?? null);
    }

    private function findInJsonLd(\Dom\HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable
    {
        $distinctDates = [];
        foreach ($this->collectArticleNodes($rawDocument) as $node) {
            $publishedAt = $this->parsePlausible($node['datePublished'] ?? null);
            if ($publishedAt === null) {
                continue;
            }
            if ($this->isNamingPage($node, $pageUrl)) {
                return $publishedAt;
            }
            $distinctDates[$publishedAt->format('U.u')] = $publishedAt;
        }

        return \count($distinctDates) === 1 ? reset($distinctDates) : null;
    }

    /** @return iterable<array<mixed>> */
    private function collectArticleNodes(\Dom\HTMLDocument $rawDocument): iterable
    {
        foreach (JsonLd::findScripts($rawDocument) as $script) {
            foreach ($this->collectNodes(JsonLd::decode($script)) as $node) {
                if (JsonLd::hasType($node, ...self::ARTICLE_TYPES)) {
                    yield $node;
                }
            }
        }
    }

    /**
     * @param array<mixed> $block
     *
     * @return iterable<array<mixed>>
     */
    private function collectNodes(array $block): iterable
    {
        if (array_is_list($block)) {
            yield from $this->collectMaps($block);

            return;
        }
        yield $block;
        $graph = $block['@graph'] ?? null;
        if (\is_array($graph) && array_is_list($graph)) {
            yield from $this->collectMaps($graph);
        }
    }

    /**
     * @param list<mixed> $nodes
     *
     * @return iterable<array<mixed>>
     */
    private function collectMaps(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if (\is_array($node) && !array_is_list($node)) {
                yield $node;
            }
        }
    }

    /** @param array<mixed> $node */
    private function isNamingPage(array $node, string $pageUrl): bool
    {
        $mainEntity = $node['mainEntityOfPage'] ?? null;
        $named = [
            $node['url'] ?? null,
            $node['@id'] ?? null,
            \is_array($mainEntity) ? ($mainEntity['@id'] ?? null) : $mainEntity,
        ];
        $expected = $this->normalizeUrl($pageUrl);

        foreach ($named as $url) {
            if (\is_string($url) && $this->normalizeUrl($url) === $expected) {
                return true;
            }
        }

        return false;
    }

    private function normalizeUrl(string $url): string
    {
        return rtrim(explode('#', $url, 2)[0], '/');
    }

    private function parsePlausible(mixed $value): ?\DateTimeImmutable
    {
        $publishedAt = \is_string($value) ? $this->parseIso8601($value) : null;
        if ($publishedAt === null) {
            return null;
        }
        $earliest = new \DateTimeImmutable(self::EARLIEST);
        $latest = $this->clock->now()->add(new \DateInterval(self::LEAD));

        return $publishedAt >= $earliest && $publishedAt <= $latest ? $publishedAt : null;
    }

    private function parseIso8601(string $value): ?\DateTimeImmutable
    {
        $trimmed = trim($value);
        if (preg_match(self::ISO_8601, $trimmed, $parts) !== 1) {
            return null;
        }
        [, $year, $month, $day] = $parts;
        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        $utc = new \DateTimeZone('UTC');
        try {
            return (new \DateTimeImmutable($trimmed, $utc))->setTimezone($utc);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }
}
