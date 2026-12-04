<?php

declare(strict_types=1);

namespace App\Service\Foundation\Sanitize;

use App\Service\Foundation\Sanitize\Support\EntryHtmlPolicy;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/** The XSS barrier on the response path; its cap exceeds every stored body, so none is cut. */
final readonly class ServedHtmlSanitizer
{
    private const int MAX_INPUT_LENGTH = 1_000_000;

    private HtmlSanitizerInterface $sanitizer;

    public function __construct()
    {
        $this->sanitizer = new HtmlSanitizer(EntryHtmlPolicy::buildConfig(self::MAX_INPUT_LENGTH));
    }

    public function sanitize(string $html): string
    {
        return $this->sanitizer->sanitize(mb_scrub($html, 'UTF-8'));
    }
}
