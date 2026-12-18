<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\Profile;

use App\Service\Foundation\Sanitize\EntrySanitizer;
use League\CommonMark\ConverterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ProfileHtmlRenderer
{
    public function __construct(
        #[Autowire(service: 'app.profile_markdown_converter')]
        private ConverterInterface $converter,
        private EntrySanitizer $sanitizer,
    ) {
    }

    public function buildHtml(?string $profileText): ?string
    {
        if ($profileText === null) {
            return null;
        }

        return $this->sanitizer->sanitize($this->converter->convert($profileText)->getContent());
    }
}
