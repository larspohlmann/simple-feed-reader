<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\Profile;

use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Text\MarkdownHtml;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ProfileHtmlRenderer
{
    public function __construct(
        #[Autowire(service: 'app.line_break_markdown_html')]
        private MarkdownHtml $markdown,
        private EntrySanitizer $sanitizer,
    ) {
    }

    public function buildHtml(?string $profileText): ?string
    {
        if ($profileText === null) {
            return null;
        }

        return $this->sanitizer->sanitize($this->markdown->toHtml($profileText));
    }
}
