<?php

declare(strict_types=1);

namespace App\Service\Foundation\Html;

use App\Service\Foundation\Html\Model\SrcsetCandidateModel;
use App\Service\Foundation\Html\Support\ImageSourceUrl;
use App\Service\Foundation\Html\Support\Srcset;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use Dom\Element;
use Uri\WhatWg\Url;

/**
 * Every version an <img> offers: its own candidate lists and the width candidates of its <picture> sources.
 */
final readonly class ImageVersions
{
    private const array RENDERABLE_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/svg+xml',
    ];

    public function __construct(private DesktopViewport $viewport)
    {
    }

    /** @return list<SrcsetCandidateModel> */
    public function collectFor(Element $image): array
    {
        $candidates = array_filter(
            [...$this->readLists($image), ...$this->readSourceWidths($image)],
            static fn (SrcsetCandidateModel $candidate): bool => ImageSourceUrl::isUsable($candidate->url)
                && $candidate->findDescriptor() !== null,
        );

        return self::preferWidths(self::dropDuplicateUrls(array_values($candidates)));
    }

    /**
     * @param list<SrcsetCandidateModel> $candidates
     * @return list<SrcsetCandidateModel>
     */
    public function resolveAgainst(array $candidates, ?string $baseUrl): array
    {
        $base = $baseUrl === null ? null : Url::parse($baseUrl);
        $resolved = [];
        foreach ($candidates as $candidate) {
            $url = self::resolveUrl($candidate->url, $base);
            if ($url !== null) {
                $resolved[] = $candidate->withUrl($url);
            }
        }

        return $resolved;
    }

    /** @param list<SrcsetCandidateModel> $candidates */
    public function writeInto(Element $image, array $candidates): void
    {
        $list = Srcset::buildList($candidates);
        if ($list === null) {
            $image->removeAttribute('data-srcset');

            return;
        }

        $image->setAttribute('data-srcset', $list);
    }

    /** @return list<SrcsetCandidateModel> */
    private function readLists(Element $element): array
    {
        $candidates = [];
        foreach (array_reverse(Srcset::LIST_ATTRIBUTES) as $attribute) {
            $candidates = [...$candidates, ...Srcset::candidates($element->getAttribute($attribute))];
        }

        return $candidates;
    }

    /** @return list<SrcsetCandidateModel> */
    private function readSourceWidths(Element $image): array
    {
        $picture = $image->parentElement;
        if ($picture === null || $picture->localName !== 'picture') {
            return [];
        }

        $candidates = [];
        foreach ($picture->getElementsByTagName('source') as $source) {
            if ($this->isRenderable($source)) {
                $candidates = [...$candidates, ...$this->readLists($source)];
            }
        }

        return array_values(array_filter(
            $candidates,
            static fn (SrcsetCandidateModel $candidate): bool => $candidate->width !== null,
        ));
    }

    private function isRenderable(Element $source): bool
    {
        $type = $source->getAttribute('type');

        return ($type === null || in_array(strtolower(trim($type)), self::RENDERABLE_TYPES, true))
            && $this->viewport->admits($source->getAttribute('media'));
    }

    /**
     * @param list<SrcsetCandidateModel> $candidates
     * @return list<SrcsetCandidateModel>
     */
    private static function dropDuplicateUrls(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate->url] ??= $candidate;
        }

        return array_values($unique);
    }

    /**
     * @param list<SrcsetCandidateModel> $candidates
     * @return list<SrcsetCandidateModel>
     */
    private static function preferWidths(array $candidates): array
    {
        $widths = array_values(array_filter(
            $candidates,
            static fn (SrcsetCandidateModel $candidate): bool => $candidate->width !== null,
        ));

        return $widths === [] ? $candidates : $widths;
    }

    private static function resolveUrl(string $url, ?Url $base): ?string
    {
        if (AbsoluteHttpUrl::matches($url)) {
            return $url;
        }

        if ($base === null || $base->getAsciiHost() === null) {
            return null;
        }

        $resolved = Url::parse($url, $base);

        return $resolved !== null && in_array($resolved->getScheme(), ['http', 'https'], true)
            ? $resolved->toAsciiString()
            : null;
    }
}
