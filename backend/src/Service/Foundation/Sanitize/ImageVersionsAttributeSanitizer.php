<?php

declare(strict_types=1);

namespace App\Service\Foundation\Sanitize;

use App\Service\Foundation\Html\Model\SrcsetCandidateModel;
use App\Service\Foundation\Html\Support\Srcset;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/** Rebuilds an image's `data-srcset` from its absolute http(s) candidates of one kind; none left drops it. */
final readonly class ImageVersionsAttributeSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): array
    {
        return ['img'];
    }

    public function getSupportedAttributes(): array
    {
        return ['data-srcset'];
    }

    public function sanitizeAttribute(
        string $element,
        string $attribute,
        string $value,
        HtmlSanitizerConfig $config,
    ): ?string {
        $usable = array_values(array_filter(
            Srcset::candidates($value),
            static fn (SrcsetCandidateModel $candidate): bool => AbsoluteHttpUrl::matches($candidate->url)
                && $candidate->findDescriptor() !== null
                && $candidate->width !== 0
                && $candidate->density !== 0.0,
        ));

        return Srcset::buildList($this->pickOneDescriptorKind($usable));
    }

    /**
     * @param list<SrcsetCandidateModel> $candidates
     *
     * @return list<SrcsetCandidateModel>
     */
    private function pickOneDescriptorKind(array $candidates): array
    {
        $widths = array_filter(
            $candidates,
            static fn (SrcsetCandidateModel $candidate): bool => $candidate->width !== null,
        );

        return $widths === [] ? $candidates : array_values($widths);
    }
}
