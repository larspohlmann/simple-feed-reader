<?php

declare(strict_types=1);

namespace App\Service\Content\Reader;

use App\Service\Foundation\Url\Support\UrlQuery;

/**
 * Recognises a bot- or consent-gate interstitial served with a 2xx status. Markers are vendor/machine strings, never
 * prose, so the check cannot reject an article that merely names a captcha; a vendor joins once its markup is seen.
 */
final readonly class LandingChallenge
{
    private const array MARKERS = [
        'cf-browser-verification',
        '/cdn-cgi/challenge-platform/',
        'id="challenge-form"',
        'anubis_challenge',
        '/.well-known/sgcaptcha/',
        '/_labrador/pow/',
    ];

    public function matches(string $html): bool
    {
        foreach (self::MARKERS as $marker) {
            if (str_contains($html, $marker)) {
                return true;
            }
        }

        return false;
    }

    public function isReturnToInterstitial(string $requestedUrl, string $landedUrl): bool
    {
        return \in_array($requestedUrl, UrlQuery::parseParameters($landedUrl), true);
    }
}
