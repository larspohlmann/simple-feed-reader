<?php

declare(strict_types=1);

namespace App\Service\Foundation\Html\Support;

use App\Service\Foundation\Html\Model\ImageRenditionModel;
use App\Service\Foundation\Html\Model\SrcsetCandidateModel;

/**
 * Reads a `srcset` list. A comma is a legal URL character (Cloudinary transforms spell `w_1456,c_limit,f_auto`, #706),
 * so, as in the HTML parsing rules, only a comma that ends a run of non-space characters separates two candidates.
 */
final class Srcset
{
    /** Attributes holding a candidate list; ImageVersions reads them reversed so `srcset` wins a duplicate URL. */
    public const array LIST_ATTRIBUTES = ['data-lazy-srcset', 'data-srcset', 'srcset'];

    /** The only descriptor that states a pixel width; `2x` states a density. */
    private const string WIDTH_DESCRIPTOR = '/^(\d+)w$/';

    /** A density descriptor; a candidate without one ranks as 1x, as the HTML spec reads it. */
    private const string DENSITY_DESCRIPTOR = '/^(\d+(?:\.\d+)?)x$/';

    public static function firstUrl(?string $srcset): ?string
    {
        return self::candidates($srcset)[0]->url ?? null;
    }

    /** The sharpest candidate; a bare list is all 1x and keeps its first candidate, as a browser would. */
    public static function widest(?string $srcset): ?ImageRenditionModel
    {
        $widest = null;
        foreach (self::candidates($srcset) as $candidate) {
            if ($widest === null || $candidate->outmeasures($widest)) {
                $widest = $candidate;
            }
        }

        return $widest?->rendition();
    }

    /** @param list<SrcsetCandidateModel> $candidates */
    public static function buildList(array $candidates): ?string
    {
        if ($candidates === []) {
            return null;
        }

        return implode(', ', array_map(
            static fn (SrcsetCandidateModel $candidate): string => trim(
                $candidate->url . ' ' . $candidate->findDescriptor(),
            ),
            $candidates,
        ));
    }

    /**
     * Width candidates when there are any: a list that mixes widths and densities is invalid.
     *
     * @param list<SrcsetCandidateModel> $candidates
     *
     * @return list<SrcsetCandidateModel>
     */
    public static function keepOneDescriptorKind(array $candidates): array
    {
        $widths = array_values(array_filter(
            $candidates,
            static fn (SrcsetCandidateModel $candidate): bool => $candidate->width !== null,
        ));

        return $widths === [] ? $candidates : $widths;
    }

    /** @return list<SrcsetCandidateModel> */
    public static function candidates(?string $srcset): array
    {
        if ($srcset === null) {
            return [];
        }

        return array_map(self::candidateFrom(...), self::candidateTokens($srcset));
    }

    /**
     * The space-separated tokens of each candidate.
     *
     * @return list<non-empty-list<string>>
     */
    private static function candidateTokens(string $srcset): array
    {
        $candidates = [];
        $current = [];

        foreach (self::spaceSeparated($srcset) as $token) {
            $value = rtrim($token, ',');
            if ($value !== '') {
                $current[] = $value;
            }
            if ($value === $token || $current === []) {
                continue;
            }
            $candidates[] = $current;
            $current = [];
        }

        if ($current !== []) {
            $candidates[] = $current;
        }

        return $candidates;
    }

    /** @return list<string> */
    private static function spaceSeparated(string $srcset): array
    {
        $tokens = preg_split('/\s+/', $srcset, -1, PREG_SPLIT_NO_EMPTY);

        return $tokens === false ? [] : $tokens;
    }

    /** @param non-empty-list<string> $tokens */
    private static function candidateFrom(array $tokens): SrcsetCandidateModel
    {
        $descriptor = $tokens[1] ?? null;

        return new SrcsetCandidateModel(
            $tokens[0],
            self::declaredWidth($descriptor),
            self::declaredDensity($descriptor),
        );
    }

    private static function declaredWidth(?string $descriptor): ?int
    {
        if ($descriptor === null || preg_match(self::WIDTH_DESCRIPTOR, $descriptor, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private static function declaredDensity(?string $descriptor): ?float
    {
        if ($descriptor === null || preg_match(self::DENSITY_DESCRIPTOR, $descriptor, $matches) !== 1) {
            return null;
        }

        return (float) $matches[1];
    }

    private function __construct()
    {
    }
}
