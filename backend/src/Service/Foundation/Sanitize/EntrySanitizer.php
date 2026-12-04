<?php

declare(strict_types=1);

namespace App\Service\Foundation\Sanitize;

use App\Service\Foundation\Sanitize\Support\EntryHtmlPolicy;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Sanitizes third-party article HTML before storage, configured in code so tests need no container. SECURITY: the
 * only barrier between feed HTML and an SPA holding its JWT in localStorage; a stored XSS here is account takeover.
 */
final readonly class EntrySanitizer
{
    private const int MAX_INPUT_LENGTH = 150_000;

    private HtmlSanitizerInterface $sanitizer;

    public function __construct(private TrailingBlankRemover $blankTail)
    {
        $this->sanitizer = new HtmlSanitizer(EntryHtmlPolicy::buildConfig(self::MAX_INPUT_LENGTH));
    }

    public function sanitize(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        // Trim the tail AFTER sanitising, so blanks the sanitiser itself leaves
        // behind — the whitespace around a stripped <script>, say — go with it.
        $clean = $this->blankTail->removeFrom(trim($this->sanitizer->sanitize($html)));

        return $clean === '' ? null : $clean;
    }
}
