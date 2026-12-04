<?php

declare(strict_types=1);

namespace App\Service\Foundation\Sanitize\Support;

use App\Service\Foundation\Sanitize\Pass\ImageVersionsAttributeSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * SECURITY: this allow-list is the XSS barrier on the write and response paths; a stored XSS is account takeover, as
 * the SPA holds its JWT in localStorage.
 */
final class EntryHtmlPolicy
{
    private function __construct()
    {
    }

    public static function buildConfig(int $maxInputLength): HtmlSanitizerConfig
    {
        return new HtmlSanitizerConfig()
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
            ->withMaxInputLength($maxInputLength);
    }
}
