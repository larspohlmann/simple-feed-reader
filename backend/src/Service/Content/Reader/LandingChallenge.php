<?php

declare(strict_types=1);

namespace App\Service\Content\Reader;

/**
 * Recognises a bot- or consent-gate interstitial served with a 2xx status. Markers are vendor/machine strings, never
 * prose, so the check cannot reject an article that merely names a captcha; a vendor joins once its markup is seen.
 * A landing whose query names the requested URL is the same kind of gate.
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
        parse_str((string) parse_url($landedUrl, \PHP_URL_QUERY), $parameters);

        return \in_array($requestedUrl, $parameters, true);
    }
}
