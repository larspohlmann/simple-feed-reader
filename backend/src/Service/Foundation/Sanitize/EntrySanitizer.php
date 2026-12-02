<?php

declare(strict_types=1);

namespace App\Service\Foundation\Sanitize;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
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
        $config = new HtmlSanitizerConfig()
            ->allowSafeElements()
            ->allowElement('img', ['src', 'alt', 'title', 'width', 'height', 'loading', 'data-srcset'])
            // The narration mark on <audio> and the slideshow mark on <figure> must cross this barrier; class
            // carries no script, so no styling or XSS hole opens.
            ->allowAttribute('class', ['audio', 'figure'])
            // The SPA renders bodies unfiltered: an id or name would become a window global (DOM clobbering).
            ->dropAttribute('id', '*')
            ->dropAttribute('name', '*')
            ->blockElement('xmp')
            ->blockElement('plaintext')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->forceAttribute('a', 'target', '_blank')
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https'])
            ->withAttributeSanitizer(new ImageVersionsAttributeSanitizer())
            ->withMaxInputLength(self::MAX_INPUT_LENGTH);

        $this->sanitizer = new HtmlSanitizer($config);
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
