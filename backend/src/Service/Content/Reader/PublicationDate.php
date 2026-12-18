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
        . '(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}(?::?\d{2})?)?)?$/';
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
        return $this->chooseFromJsonLd($rawDocument, $pageUrl)
            ?? $this->parsePlausible(MetaTags::contentByKey($rawDocument)['article:published_time'] ?? null);
    }

    private function chooseFromJsonLd(\Dom\HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable
    {
        $dated = [];
        foreach ($this->collectArticleNodes($rawDocument) as $node) {
            $publishedAt = $this->parsePlausible($node['datePublished'] ?? null);
            if ($publishedAt === null) {
                continue;
            }
            if ($this->namesPage($node, $pageUrl)) {
                return $publishedAt;
            }
            $dated[$publishedAt->format('U.u')] = $publishedAt;
        }

        return \count($dated) === 1 ? reset($dated) : null;
    }

    /** @return iterable<array<mixed>> */
    private function collectArticleNodes(\Dom\HTMLDocument $rawDocument): iterable
    {
        foreach (JsonLd::findScripts($rawDocument) as $script) {
            foreach ($this->collectNodes(JsonLd::decode($script)) as $node) {
                if ($this->isArticle($node)) {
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
        if (!array_is_list($block)) {
            yield $block;
            $graph = $block['@graph'] ?? null;
            $block = \is_array($graph) && array_is_list($graph) ? $graph : [];
        }
        foreach ($block as $node) {
            if (\is_array($node) && !array_is_list($node)) {
                yield $node;
            }
        }
    }

    /** @param array<mixed> $node */
    private function isArticle(array $node): bool
    {
        $type = $node['@type'] ?? [];
        foreach (\is_array($type) ? $type : [$type] as $name) {
            if (\is_string($name) && \in_array($name, self::ARTICLE_TYPES, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<mixed> $node */
    private function namesPage(array $node, string $pageUrl): bool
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
        return rtrim(strstr($url . '#', '#', true) ?: '', '/');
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
        if (preg_match(self::ISO_8601, trim($value), $parts) !== 1) {
            return null;
        }
        [, $year, $month, $day] = $parts;
        $hasValidCalendarDate = checkdate((int) $month, (int) $day, (int) $year);
        $hasValidClock = (int) ($parts[4] ?? 0) <= 23 && (int) ($parts[5] ?? 0) <= 59 && (int) ($parts[6] ?? 0) <= 59;
        if (!$hasValidCalendarDate || !$hasValidClock) {
            return null;
        }

        $utc = new \DateTimeZone('UTC');
        try {
            return (new \DateTimeImmutable(trim($value), $utc))->setTimezone($utc);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }
}
